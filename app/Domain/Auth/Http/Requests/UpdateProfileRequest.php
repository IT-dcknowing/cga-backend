<?php

namespace App\Domain\Auth\Http\Requests;

use App\Domain\Users\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/v1/me (F-AUTH-05) : prénom, nom, e-mail (facultatif, unique quelle que soit la casse).
 */
class UpdateProfileRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['present', 'nullable', 'string', 'email', 'max:255', $this->uniqueEmail(...)],
        ];
    }

    /**
     * Unicité à la casse près : les e-mails sont stockés en minuscules (User::email(), décision 0020) ;
     * la saisie est comparée de même, sans quoi un doublon passerait la validation et heurterait l'index.
     *
     * @param  Closure(string): mixed  $fail
     */
    private function uniqueEmail(string $attribute, mixed $value, Closure $fail): void
    {
        $taken = is_string($value) && User::query()
            ->where('email', mb_strtolower(trim($value)))
            ->whereKeyNot($this->user()?->getAuthIdentifier())
            ->exists();

        if ($taken) {
            $fail(__('validation.unique', ['attribute' => __('validation.attributes.email')]));
        }
    }
}
