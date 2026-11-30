<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Http\Requests\Concerns\RouteBankingMember;
use App\Support\Config\SettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /api/v1/cga/members/{member}/banking/consent : accord écrit de l'adhérent recueilli par le CGA (RG-BNK-01),
 * en multipart — l'accord signé, PDF, JPG ou PNG, files.max_upload_mb au plus. L'accord en ligne est donné par
 * l'adhérent lui-même depuis « Ma bancabilité ».
 */
class RecordWrittenConsentRequest extends FormRequest
{
    use RouteBankingMember;

    /**
     * @return array<string, list<string>>
     */
    public function rules(SettingsService $settings): array
    {
        return [
            'proof' => ['required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:'.((int) $settings->get('files.max_upload_mb') * 1024)],
        ];
    }

    public function proof(): UploadedFile
    {
        /** @var UploadedFile $file fichier exigé par les règles */
        $file = $this->validated('proof');

        return $file;
    }
}
