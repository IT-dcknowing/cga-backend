<?php

namespace App\Domain\Platform\Http\Requests;

use App\Support\Config\SettingsService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/cga/support-access-logs et /api/v1/platform/support-access-logs (RG-SEC-04) : page, taille de page
 * (limitée par pagination.max) et, pour l'administrateur de la plateforme, le CGA à filtrer. Seules les valeurs
 * validées sont lues (02-TRD §6.7) ; le contrôleur vérifie l'espace.
 */
class ListPlatformAccessLogsRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(SettingsService $settings): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.(int) $settings->get('pagination.max')],
            'organization_id' => ['nullable', 'string', 'ulid'],
        ];
    }

    public function perPage(SettingsService $settings): int
    {
        return (int) ($this->validated('per_page') ?? $settings->get('pagination.default'));
    }

    public function organizationId(): ?string
    {
        $id = $this->validated('organization_id');

        return is_string($id) ? $id : null;
    }
}
