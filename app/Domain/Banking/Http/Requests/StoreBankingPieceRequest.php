<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Http\Requests\Concerns\RouteBankingMember;
use App\Domain\Banking\Models\BankingPieceType;
use App\Support\Config\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /api/v1/cga/members/{member}/banking/pieces/{bankingPieceType} : dépôt d'une pièce du dossier bancaire
 * (F-BNK-02), en multipart — PDF, JPG ou PNG, files.max_upload_mb au plus ; date de délivrance exigée pour une pièce
 * à durée de validité (RG-BNK-02), exercice pour les états financiers (millésime).
 */
class StoreBankingPieceRequest extends FormRequest
{
    use RouteBankingMember;

    /**
     * @return array<string, list<string>>
     */
    public function rules(SettingsService $settings): array
    {
        $type = $this->pieceType();

        return [
            'file' => ['required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:'.((int) $settings->get('files.max_upload_mb') * 1024)],
            'issued_on' => [$type->validity_months !== null ? 'required' : 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'fiscal_year' => [$type->vintage_offset !== null ? 'required' : 'nullable', 'integer', 'min:2000', 'max:'.today()->year],
        ];
    }

    /**
     * @throws AuthorizationException route sans pièce
     */
    public function pieceType(): BankingPieceType
    {
        $type = $this->route('bankingPieceType');

        return $type instanceof BankingPieceType ? $type : throw new AuthorizationException;
    }

    public function upload(): UploadedFile
    {
        /** @var UploadedFile $file fichier exigé par les règles */
        $file = $this->validated('file');

        return $file;
    }

    public function issuedOn(): ?CarbonImmutable
    {
        $date = $this->validated('issued_on');

        return is_string($date) ? CarbonImmutable::parse($date) : null;
    }

    public function fiscalYear(): ?int
    {
        $year = $this->validated('fiscal_year');

        return $year === null ? null : (int) $year;
    }
}
