<?php

use App\Domain\Auth\Models\Invitation;
use App\Domain\Closing\Models\ClosingCampaign;
use App\Domain\Closing\Models\ClosingCampaignItem;
use App\Domain\Concerns\Models\Concern;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Enums\OrganizationStatus;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Referentials\Models\TaxOffice;
use App\Domain\Trainings\Models\Training;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Support\Config\SettingsService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Spa;

/*
 * Jeu de démonstration (SEED_DEMO=true) : comptes fictifs du SPA et de la collection Postman.
 */

beforeEach(function () {
    config(['cga.seed.demo.enabled' => true]);
    Storage::fake();
});

it('crée les CGA et les comptes de démonstration, rejouable sans doublon', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(Organization::query()->whereIn('numbering_abbreviation', ['DCK', 'DEMOB', 'DEMOS', 'DEMOE'])->count())->toBe(4)
        ->and(Organization::query()->where('numbering_abbreviation', 'DEMOS')->value('status'))->toBe(OrganizationStatus::Suspended)
        ->and(Organization::query()->where('agreement_number', 'like', '%/SEPMBPE/DGI')->count())->toBe(4)
        ->and(TaxOffice::query()->whereIn('code', ['DEMO-PLT', 'DEMO-BKE'])->distinct()->count('regional_directorate_id'))->toBe(2)
        ->and(User::query()->where('phone', 'like', '+225070000001_')->orWhere('phone', 'like', '+225070000000_')->count())->toBe(12)
        ->and(Membership::query()->whereHas('user', fn ($q) => $q->where('phone', '+2250700000011'))->value('role'))->toBe(Role::MemberOwner)
        ->and(Membership::query()->whereHas('user', fn ($q) => $q->where('phone', '+2250700000003'))->count())->toBe(3)
        ->and(Member::query()->withoutGlobalScopes()->where('ncc', '9000001T')->where('status', 'radiated')->count())->toBe(1)
        ->and(Invitation::query()->count())->toBe(2)
        ->and(Invitation::query()->whereNotNull('revoked_at')->count())->toBe(1)
        ->and(ClosingCampaign::query()->withoutGlobalScopes()->where('fiscal_year', now()->year - 1)->count())->toBe(1)
        ->and(ClosingCampaignItem::query()->withoutGlobalScopes()->whereHas('member', fn ($q) => $q->withoutGlobalScopes()->where('ncc', '9300001D'))->count())->toBe(1)
        ->and(Concern::query()->withoutGlobalScopes()->pluck('level')->map->value->sort()->values()->all())->toBe(['cga_to_cncga', 'member_to_cga'])
        ->and(Training::query()->withoutGlobalScopes()->where('status', 'published')->count())->toBe(2)
        ->and(app(SettingsService::class)->get('rate_limit.otp'))->toBe(['max_attempts' => 3, 'decay_minutes' => 1]);
});

it('ouvre la session des comptes de démonstration, et refuse le compte désactivé', function () {
    $this->seed(DatabaseSeeder::class);
    $password = config('cga.seed.demo.password');

    $this->withHeaders(Spa::headers())->postJson('/api/v1/auth/login', ['identifier' => '0700000003', 'password' => $password])
        ->assertOk()->assertJsonCount(3, 'data.memberships')->assertJsonPath('data.active_membership_id', null);
    $this->withHeaders(Spa::headers())->postJson('/api/v1/auth/login', ['identifier' => '0700000005', 'password' => $password])
        ->assertForbidden();
    $this->withHeaders(Spa::headers())->getJson('/api/v1/auth/invitations/'.config('cga.seed.demo.invitation_token'))
        ->assertOk()->assertJsonPath('data.first_name', 'Fatou');
    $this->withHeaders(Spa::headers())->getJson('/api/v1/auth/invitations/'.config('cga.seed.demo.revoked_invitation_token'))
        ->assertOk()->assertJsonPath('data.status', 'invalid');
});

it('9.8 : ne contient que des données fictives (e-mails .demo, téléphones des plages de démonstration ou neutres)', function () {
    // +2250000000000 : numéro neutre par défaut de la plateforme et du CNCGA (SEED_PLATFORM_PHONE, SEED_CNCGA_PHONE).
    $this->seed(DatabaseSeeder::class);

    $emails = collect([
        ...User::query()->pluck('email'),
        ...Organization::query()->pluck('email'),
        ...Member::query()->withoutGlobalScopes()->pluck('email'),
    ])->filter();
    $phones = collect([
        ...User::query()->pluck('phone'),
        ...Organization::query()->pluck('phone_1'),
        ...Member::query()->withoutGlobalScopes()->pluck('phone'),
    ])->filter();

    expect($emails->reject(static fn (string $email): bool => str_ends_with($email, '.demo'))->values()->all())->toBe([])
        ->and($phones->reject(static fn (string $phone): bool => preg_match('/^\+225(0000000000|0700000\d{3}|0707000\d{3}|272244\d{4}|273163\d{4})$/', $phone) === 1)->values()->all())->toBe([])
        ->and(Membership::query()->whereHas('user', fn ($q) => $q->where('email', 'gerant@cga-courriel.demo'))->value('role'))->toBe(Role::CgaManager);
});

it('n\'est pas chargé sans SEED_DEMO', function () {
    config(['cga.seed.demo.enabled' => false]);

    $this->seed(DatabaseSeeder::class);

    expect(User::query()->count())->toBe(0);
});
