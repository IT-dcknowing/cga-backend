<?php

namespace App\Domain\Members\Http\Requests;

use App\Domain\Members\Http\Requests\Concerns\RouteMember;
use App\Support\Config\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * POST /api/v1/cga/members/{member}/accesses/extend : « Prolonger la consultation » d'un adhérent radié
 * (RG-ADH-12), par le gérant. La nouvelle date de fin est choisie par le CGA : après aujourd'hui, et au
 * plus tard au terme de la conservation d'un dossier radié (PRD §7, retention.radiated_member_years) ;
 * l'Action vérifie qu'elle dépasse le terme actuel.
 */
class ExtendMemberAccessRequest extends FormRequest
{
    use RouteMember;

    public function authorize(): bool
    {
        return Gate::allows('manageAccesses', $this->member());
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'until' => ['required', 'date_format:Y-m-d', 'after:'.today()->toDateString(), 'before_or_equal:'.$this->latest()->toDateString()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'until.after' => __('members.accesses.until_after_today'),
            'until.before_or_equal' => __('members.accesses.until_beyond_retention', ['date' => $this->latest()->format('d/m/Y')]),
        ];
    }

    public function until(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->validated('until'))->startOfDay();
    }

    /**
     * Dernière date possible : un accès ne survit pas aux données du dossier qu'il ouvre.
     */
    private function latest(): CarbonImmutable
    {
        return today()->toImmutable()->addYears((int) app(SettingsService::class)->get('retention.radiated_member_years'));
    }
}
