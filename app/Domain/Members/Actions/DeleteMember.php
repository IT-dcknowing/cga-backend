<?php

namespace App\Domain\Members\Actions;

use App\Domain\Audit\AuditLogger;
use App\Domain\Documents\Enums\DocumentStatus;
use App\Domain\Documents\Enums\DocumentType;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Documents\Support\DocumentFormat;
use App\Domain\Members\Enums\MemberStatus;
use App\Domain\Members\Enums\RadiationStatus;
use App\Domain\Members\Models\Member;
use App\Domain\Members\Models\Radiation;
use App\Domain\Payments\Actions\SyncEntryFee;
use App\Domain\Trainings\Actions\PromoteWaitlist;
use App\Domain\Trainings\Enums\RegistrationStatus;
use App\Domain\Trainings\Enums\TrainingStatus;
use App\Domain\Trainings\Models\Training;
use App\Domain\Trainings\Models\TrainingRegistration;
use App\Domain\Trainings\Support\TrainingAccess;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * « Supprimer l'adhérent » (décision 0026) : un brouillon suit RG-ADH-01 (DeleteDraft) ; tout autre dossier,
 * quel que soit son statut ou son historique, est supprimé logiquement (`deleted_at`) : il quitte les listes,
 * les écrans, les relances et les états. Ce qui était en cours pour lui s'arrête dans la même transaction :
 * accès en ligne désactivés, droit d'adhésion non payé annulé, demande de radiation annulée (elle ne pourrait
 * plus être validée), documents en production ou en échec et attestation en cours de validité annulés,
 * inscriptions aux formations à venir annulées (la place libérée revient à la liste d'attente). Factures,
 * paiements, documents produits et échéances restent en base, rattachés au dossier. Le motif va au journal
 * des modifications.
 */
class DeleteMember
{
    public function __construct(
        private readonly DeleteDraft $deleteDraft,
        private readonly SetMemberAccessStatus $accesses,
        private readonly SyncEntryFee $entryFee,
        private readonly PromoteWaitlist $waitlist,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $reason  motif de la suppression, obligatoire hors brouillon (DeleteMemberRequest)
     */
    public function execute(Member $member, ?string $reason, User $actor): void
    {
        DB::transaction(function () use ($member, $reason, $actor): void {
            $member = Member::query()->lockForUpdate()->findOrFail($member->id);
            $context = ['reason' => $reason, 'status' => $member->status->value, 'portfolio' => $member->portfolio->value];

            if ($member->status === MemberStatus::Draft) {
                $this->deleteDraft->execute($member);
            } else {
                $member->accesses()
                    ->where('status', '!=', MembershipStatus::Disabled)
                    ->get()
                    ->each(fn (Membership $access): Membership => $this->accesses->disable($access));

                $member->delete();
                $this->entryFee->execute($member);
                $this->cancelPendingRadiation($member, (string) $reason, $actor);
                $this->cancelDocuments($member, $actor);
                $this->cancelRegistrations($member);
            }

            $this->audit->record('member_deleted', $member, context: $context);
        });
    }

    private function cancelPendingRadiation(Member $member, string $reason, User $actor): void
    {
        $radiations = Radiation::query()->where('member_id', $member->id)->where('status', RadiationStatus::Requested)->lockForUpdate()->get();
        foreach ($radiations as $radiation) {
            $radiation->status = RadiationStatus::Cancelled;
            $radiation->cancelled_at = now()->toImmutable();
            $radiation->cancelled_by = $actor->id;
            $radiation->cancel_reason = (string) __('members.deletion.radiation_cancel_reason', ['reason' => $reason]);
            $radiation->save();
        }
    }

    /**
     * Documents qui ne seront jamais produits (le dossier n'existe plus pour les composeurs) et attestation
     * d'adhésion encore valide, comme à la radiation (RG-DOC-08). Le Job de production ignore un document annulé.
     */
    private function cancelDocuments(Member $member, User $actor): void
    {
        $documents = GeneratedDocument::query()
            ->where('member_id', $member->id)
            ->where(static fn (Builder $query) => $query
                ->whereIn('status', [DocumentStatus::Generating, DocumentStatus::Failed])
                ->orWhere(static fn (Builder $certificate) => $certificate
                    ->where('type', DocumentType::MembershipCertificate)
                    ->where('status', DocumentStatus::Valid)
                    ->where(static fn (Builder $validity) => $validity->whereNull('valid_until')->orWhere('valid_until', '>=', today()))))
            ->lockForUpdate()
            ->get();

        $now = now()->toImmutable();
        foreach ($documents as $document) {
            $document->status = DocumentStatus::Cancelled;
            $document->cancelled_at = $now;
            $document->cancelled_by = $actor->id;
            $document->cancel_reason = (string) __('documents.member_deleted_cancel_reason', ['date' => DocumentFormat::shortDate($now)]);
            $document->save();
        }
    }

    /**
     * Inscriptions aux formations publiées qui n'ont pas commencé : annulées sans notification (les accès
     * sont désactivés) ; une place libérée revient à la liste d'attente (RG-FOR-03).
     */
    private function cancelRegistrations(Member $member): void
    {
        TrainingAccess::acrossCentres(function () use ($member): void {
            $now = CarbonImmutable::now();
            $registrations = TrainingRegistration::query()
                ->where('member_id', $member->id)
                ->whereIn('status', RegistrationStatus::active())
                ->whereIn('training_id', Training::query()->where('status', TrainingStatus::Published)->where('starts_at', '>', $now)->select('id'))
                ->lockForUpdate()
                ->get();

            foreach ($registrations as $registration) {
                $registration->status = RegistrationStatus::Cancelled;
                $registration->waitlist_position = null;
                $registration->cancelled_at = $now;
                $registration->save();
            }

            $registrations->pluck('training_id')->unique()->each(
                fn (string $trainingId): int => $this->waitlist->execute(Training::query()->findOrFail($trainingId)),
            );
        });
    }
}
