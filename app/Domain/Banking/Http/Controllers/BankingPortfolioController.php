<?php

namespace App\Domain\Banking\Http\Controllers;

use App\Domain\Banking\Actions\ChangeFinancingStatus;
use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Banking\Enums\Grade;
use App\Domain\Banking\Http\Requests\ChangeFinancingStatusRequest;
use App\Domain\Banking\Http\Requests\ListBankingPortfolioRequest;
use App\Domain\Banking\Http\Resources\BankingPortfolioResource;
use App\Domain\Banking\Http\Resources\FinancingRequestResource;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Members\Enums\Portfolio;
use App\Domain\Members\Models\Member;
use App\Domain\Members\Support\Ncc;
use App\Support\Config\SettingsService;
use App\Support\Database\Extensions;
use App\Support\Http\BaseApiController;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * /api/v1/cga/banking : portefeuille bancaire du centre (APPFLOW §4.4) — dossiers qui ont eu un consentement, avec
 * leur dernier score, leur note, leurs pièces obligatoires et leurs demandes en cours ; changement de statut d'une
 * demande. Portefeuille Cabinet seulement avec members.cabinet.view (RG-PTF-02).
 */
class BankingPortfolioController extends BaseApiController
{
    public function index(ListBankingPortfolioRequest $request, TenantContext $context, SettingsService $settings, BankingDossier $dossier): AnonymousResourceCollection|JsonResponse
    {
        return $this->handle(function () use ($request, $context, $settings, $dossier): AnonymousResourceCollection {
            $latestScore = BankingScore::query()->select('score')->whereColumn('member_id', 'members.id')->latest('computed_at')->latest('id')->limit(1);
            $members = Member::query()
                ->select('members.*')
                ->selectSub($latestScore, 'latest_score')
                ->whereIn('id', BankingConsent::query()->select('member_id'))
                ->when(! $context->allows('members.cabinet.view'), static fn (Builder $query) => $query->where('portfolio', Portfolio::Cga))
                ->when($request->search(), static function (Builder $query, string $search): void {
                    $pattern = '%'.addcslashes(mb_strtolower($search), '\\%_').'%';
                    $accentless = Extensions::unaccent('search_text').' ILIKE '.Extensions::unaccent('?');
                    $query->where(static function (Builder $inner) use ($accentless, $pattern, $search): void {
                        // @phpstan-ignore cga.rawSqlWithVariable (la colonne search_text est écrite dans le code ; la saisie est liée en paramètre)
                        $inner->whereRaw($accentless, [$pattern])->orWhere('ncc', Ncc::normalize($search));
                    });
                })
                // Note du dernier score : un score sans score plus récent du même dossier. La requête extérieure garde le
                // cloisonnement (dossiers du centre seulement).
                ->when($request->grade(), static fn (Builder $query, Grade $grade) => $query->whereIn('id', DB::query()
                    ->from('banking_scores as latest')
                    ->select('latest.member_id')
                    ->where('latest.grade', $grade->value)
                    ->whereNotExists(static fn (QueryBuilder $newer) => $newer->from('banking_scores as newer')
                        ->whereColumn('newer.member_id', 'latest.member_id')
                        ->whereColumn('newer.computed_at', '>', 'latest.computed_at'))))
                ->when($request->consent() === 'active', static fn (Builder $query) => $query->whereIn('id', BankingConsent::query()->whereNull('withdrawn_at')->select('member_id')))
                ->when($request->consent() === 'withdrawn', static fn (Builder $query) => $query->whereNotIn('id', BankingConsent::query()->whereNull('withdrawn_at')->select('member_id')));

            $sort = $request->sort();
            $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
            $column = ltrim($sort, '-') === 'score' ? 'latest_score' : 'company_name';
            // Les dossiers sans score viennent toujours en dernier.
            match (true) {
                $column === 'latest_score' && $direction === 'desc' => $members->orderByRaw('latest_score desc nulls last'),
                $column === 'latest_score' => $members->orderByRaw('latest_score asc nulls last'),
                default => $members->orderBy('company_name', $direction),
            };
            $page = $members->orderBy('company_name')->orderBy('id')->paginate($request->perPage($settings));

            $collection = $page->getCollection();
            $summaries = $dossier->summaries($collection);
            $scores = BankingScore::query()->whereIn('member_id', $collection->pluck('id'))->orderBy('computed_at')->orderBy('id')->get()->keyBy('member_id');
            $active = BankingConsent::query()->whereIn('member_id', $collection->pluck('id'))->whereNull('withdrawn_at')->pluck('member_id')->flip();
            $open = FinancingRequest::query()->whereIn('member_id', $collection->pluck('id'))->whereIn('status', [FinancingStatus::Preparing, FinancingStatus::Submitted])
                ->get(['member_id'])->countBy('member_id');
            $page->setCollection($collection->map(static fn (Member $member): BankingPortfolioResource => new BankingPortfolioResource(
                $member,
                $scores->get($member->id),
                $summaries[$member->id],
                $active->has($member->id),
                (int) ($open[$member->id] ?? 0),
            )));

            return BankingPortfolioResource::collection($page);
        }, action: 'banking.portfolio.index');
    }

    public function changeStatus(ChangeFinancingStatusRequest $request, FinancingRequest $financingRequest, ChangeFinancingStatus $change): FinancingRequestResource|JsonResponse
    {
        return $this->handle(function () use ($request, $change): FinancingRequestResource {
            $financing = $change->execute($request->financingRequest(), $request->status(), $request->reason());
            $this->logSubject($financing);

            return new FinancingRequestResource($financing);
        }, action: 'banking.requests.status');
    }
}
