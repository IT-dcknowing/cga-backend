<?php

namespace App\Domain\Members\Http\Requests;

use App\Domain\Members\Enums\MemberStatus;
use App\Domain\Members\Http\Requests\Concerns\RouteMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * DELETE /api/v1/cga/members/{member} : « Supprimer » un dossier (décision 0026). Le motif est obligatoire,
 * sauf pour un brouillon (RG-ADH-01).
 */
class DeleteMemberRequest extends FormRequest
{
    use RouteMember;

    public function authorize(): bool
    {
        return Gate::allows('delete', $this->member());
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => [Rule::requiredIf($this->member()->status !== MemberStatus::Draft), 'nullable', 'string', 'max:1000'],
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
    }
}
