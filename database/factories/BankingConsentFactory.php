<?php

namespace Database\Factories;

use App\Domain\Banking\Enums\ConsentMethod;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * Consentement bancaire de test : donné en ligne par l'adhérent, en cours.
 *
 * @extends Factory<BankingConsent>
 */
class BankingConsentFactory extends Factory
{
    protected $model = BankingConsent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory()->active(),
            'organization_id' => fn (array $attributes): string => (string) Tenancy::bypass(static fn () => Member::query()->whereKey($attributes['member_id'])->value('organization_id'), 'Fabrique de test : centre du dossier.'),
            'method' => ConsentMethod::Online,
            'given_by_user_id' => User::factory(),
            'recorded_by_user_id' => fn (array $attributes): string => (string) $attributes['given_by_user_id'],
            'proof_file_id' => null,
            'consent_text' => 'Texte de consentement de test.',
            'consent_text_sha256' => hash('sha256', 'Texte de consentement de test.'),
            'given_at' => now(),
            'withdrawn_at' => null,
            'withdrawn_by_user_id' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        return Tenancy::bypass(fn () => parent::create($attributes, $parent), 'Fabrique de test : consentement bancaire.');
    }
}
