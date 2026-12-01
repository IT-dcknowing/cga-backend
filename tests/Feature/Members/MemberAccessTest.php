<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Auth\Notifications\AccessGrantedNotification;
use App\Domain\Auth\Notifications\InvitationNotification;
use App\Domain\Members\Enums\MemberStatus;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\Spa;

/*
 * Accès en ligne de l'adhérent (06-IMPLEMENTATION-PLAN étape 2.5, F-ADH-09) : accès principal et
 * secondaires invités par le gérant (rôles member_owner et member_user), renvoi, désactivation.
 */

beforeEach(function () {
    Notification::fake();
});

function accessManager(): Membership
{
    return Membership::factory()->role(Role::CgaManager)->create();
}

function accessMember(Membership $manager, array $overrides = []): Member
{
    return Member::factory()->active()->create(['organization_id' => $manager->organization_id, ...$overrides]);
}

function inviteAccess(Membership $agent, Member $member, array $overrides = []): TestResponse
{
    return inSpace($agent)->postJson("/api/v1/cga/members/{$member->id}/accesses", [
        'first_name' => 'Aya', 'last_name' => 'Kouamé', 'phone' => '07 11 22 33 44', 'role' => 'member_owner', ...$overrides,
    ]);
}

function accessAction(Membership $agent, Member $member, string $accessId, string $action, array $input = []): TestResponse
{
    return inSpace($agent)->postJson("/api/v1/cga/members/{$member->id}/accesses/{$accessId}/{$action}", $input);
}

it('F-ADH-09 invite l\'accès principal par SMS ; activé, il ouvre l\'espace de l\'adhérent', function () {
    $manager = accessManager();
    $member = accessMember($manager);

    $access = inviteAccess($manager, $member)
        ->assertCreated()
        ->assertJsonPath('data.role', 'member_owner')
        ->assertJsonPath('data.first_name', 'Aya')
        ->assertJsonPath('data.phone', '+2250711223344')
        ->assertJsonPath('data.status', 'invited')
        ->assertJsonPath('data.invitation.channel', 'sms')
        ->assertJsonPath('data.can.resend_invitation', true)
        ->json('data.id');

    $user = User::query()->where('phone', '+2250711223344')->sole();
    expect(Membership::query()->findOrFail($access)->member_id)->toBe($member->id);
    $link = '';
    Notification::assertSentTo($user, InvitationNotification::class, function (InvitationNotification $notification) use (&$link): bool {
        $link = $notification->link;

        return true;
    });

    $token = basename(parse_url($link, PHP_URL_PATH) ?: '');
    $this->withHeaders(Spa::headers())->postJson("/api/v1/auth/invitations/{$token}/accept", ['password' => 'Abidjan-Plateau-2026', 'accepted_terms' => true])->assertOk();
    expect(Membership::query()->findOrFail($access)->status)->toBe(MembershipStatus::Active);
    $this->flushSession();
    auth()->forgetGuards();

    inSpace($manager)->getJson("/api/v1/cga/members/{$member->id}/accesses")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonPath('data.0.invitation', null)
        ->assertJsonPath('data.0.can.disable', true);
});

it('donne un accès secondaire à un compte existant ; refuse un second accès principal et un doublon', function () {
    $manager = accessManager();
    $member = accessMember($manager);
    $agent = Membership::factory()->role(Role::CgaAccountant)->create();
    inviteAccess($manager, $member)->assertCreated();

    inviteAccess($manager, $member, ['phone' => $agent->user->phone, 'role' => 'member_user'])
        ->assertCreated()
        ->assertJsonPath('data.role', 'member_user')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.first_name', $agent->user->first_name);
    Notification::assertSentTo($agent->user, AccessGrantedNotification::class);

    inviteAccess($manager, $member, ['phone' => '0722334455'])->assertStatus(409)->assertJsonPath('code', 'member_owner_exists');
    inviteAccess($manager, $member, ['role' => 'member_user'])->assertStatus(409)->assertJsonPath('code', 'member_access_exists');
    inviteAccess($manager, $member, ['role' => 'cga_manager', 'phone' => ''])->assertUnprocessable()->assertJsonValidationErrors(['role', 'phone']);
    inSpace($manager)->getJson("/api/v1/cga/members/{$member->id}/accesses")->assertJsonCount(2, 'data')->assertJsonPath('data.0.role', 'member_owner');
});

it('renvoie l\'invitation, désactive puis réactive un accès', function () {
    $manager = accessManager();
    $member = accessMember($manager);
    $owner = inviteAccess($manager, $member)->json('data.id');
    $user = User::query()->where('phone', '+2250711223344')->sole();

    accessAction($manager, $member, $owner, 'resend', ['channel' => 'sms'])->assertOk()->assertJsonPath('data.status', 'invited');
    Notification::assertSentToTimes($user, InvitationNotification::class, 2);

    accessAction($manager, $member, $owner, 'disable')->assertOk()->assertJsonPath('data.status', 'disabled')->assertJsonPath('data.can.enable', true);
    accessAction($manager, $member, $owner, 'disable')->assertStatus(409)->assertJsonPath('code', 'access_already_disabled');
    accessAction($manager, $member, $owner, 'resend')->assertStatus(409)->assertJsonPath('code', 'access_not_invited');

    $second = inviteAccess($manager, $member, ['phone' => '0722334455'])->assertCreated()->json('data.id');
    accessAction($manager, $member, $owner, 'enable')->assertStatus(409)->assertJsonPath('code', 'member_owner_exists');
    accessAction($manager, $member, $second, 'disable')->assertOk();
    accessAction($manager, $member, $owner, 'enable')->assertOk()->assertJsonPath('data.status', 'invited');
    accessAction($manager, $member, $owner, 'enable')->assertStatus(409)->assertJsonPath('code', 'access_not_disabled');
});

it('réserve la gestion des accès au gérant, refuse un brouillon, un dossier radié et l\'accès d\'un autre dossier', function () {
    $manager = accessManager();
    $member = accessMember($manager);
    $expert = Membership::factory()->role(Role::CgaAccountantExpert)->create(['organization_id' => $manager->organization_id]);
    $owner = inviteAccess($manager, $member)->json('data.id');

    inviteAccess($expert, $member, ['phone' => '0722334455'])->assertForbidden();
    accessAction($expert, $member, $owner, 'disable')->assertForbidden();
    inSpace($expert)->getJson("/api/v1/cga/members/{$member->id}/accesses")->assertOk()->assertJsonPath('data.0.can.disable', false);

    inviteAccess($manager, Member::factory()->create(['organization_id' => $manager->organization_id]))->assertStatus(409)->assertJsonPath('code', 'member_draft');
    inviteAccess($manager, accessMember($manager, ['status' => MemberStatus::Radiated]))->assertStatus(409)->assertJsonPath('code', 'member_closed');
    accessAction($manager, accessMember($manager), $owner, 'disable')->assertNotFound();

    accessAction($manager, $member, $owner, 'disable')->assertOk();
    Member::query()->withoutGlobalScopes()->whereKey($member->id)->update(['status' => MemberStatus::Radiated]);
    accessAction($manager, $member, $owner, 'enable')->assertStatus(409)->assertJsonPath('code', 'member_closed');
    expect(Membership::query()->findOrFail($owner)->status)->toBe(MembershipStatus::Disabled);
});

/**
 * Adhérent radié dont les accès sont en consultation seule jusqu'au terme donné (RG-ADH-12), plus un accès
 * déjà fermé.
 *
 * @return array{member: Member, accesses: list<Membership>, closed: Membership}
 */
function radiatedWithReadOnlyAccesses(Membership $manager, string $until): array
{
    $member = accessMember($manager, ['status' => MemberStatus::Radiated]);
    $access = static fn (Role $role, MembershipStatus $status, ?string $end): Membership => Membership::factory()->create([
        'organization_id' => $manager->organization_id, 'member_id' => $member->id, 'role' => $role, 'status' => $status, 'read_only_until' => $end,
    ]);

    return [
        'member' => $member,
        'accesses' => [$access(Role::MemberOwner, MembershipStatus::ReadOnly, $until), $access(Role::MemberUser, MembershipStatus::ReadOnly, $until)],
        'closed' => $access(Role::MemberUser, MembershipStatus::Disabled, null),
    ];
}

function extendAccess(Membership $agent, Member $member, ?string $until): TestResponse
{
    return inSpace($agent)->postJson("/api/v1/cga/members/{$member->id}/accesses/extend", $until === null ? [] : ['until' => $until]);
}

describe('prolongation de la consultation d\'un adhérent radié (RG-ADH-12)', function () {
    it('RG-ADH-12 prolonge, à la date choisie par le gérant, tous les accès encore en consultation ; un accès fermé ne se rouvre pas', function () {
        $this->travelTo('2026-12-01 10:00:00');
        $manager = accessManager();
        ['member' => $member, 'accesses' => $accesses, 'closed' => $closed] = radiatedWithReadOnlyAccesses($manager, '2026-12-20');

        $listed = collect(inSpace($manager)->getJson("/api/v1/cga/members/{$member->id}/accesses")->assertOk()->json('data'))->keyBy('id');
        expect($listed[$accesses[0]->id]['can']['extend_read_only'])->toBeTrue()
            ->and($listed[$accesses[1]->id]['can']['extend_read_only'])->toBeTrue()
            ->and($listed[$closed->id]['can']['extend_read_only'])->toBeFalse();

        extendAccess($manager, $member, '2027-06-30')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.read_only_until', '2027-06-30')
            ->assertJsonPath('data.1.read_only_until', '2027-06-30')
            ->assertJsonPath('data.0.status', 'read_only');

        foreach ($accesses as $access) {
            expect($access->refresh()->read_only_until?->toDateString())->toBe('2027-06-30')
                ->and(AuditLog::query()->where('event', 'updated')->where('subject_id', $access->id)->latest('id')->firstOrFail()->changes)->toHaveKey('read_only_until');
        }
        expect($closed->refresh())->status->toBe(MembershipStatus::Disabled)->read_only_until->toBeNull();
    });

    it('RG-ADH-12 l\'accès prolongé reste ouvert à l\'ancien terme et se ferme au nouveau', function () {
        $this->travelTo('2026-12-01 10:00:00');
        $manager = accessManager();
        ['member' => $member, 'accesses' => [$owner]] = radiatedWithReadOnlyAccesses($manager, '2026-12-20');
        extendAccess($manager, $member, '2027-01-31')->assertOk();

        $this->travelTo('2026-12-21 08:00:00');
        $this->artisan('members:radiation-expiry')->assertSuccessful();
        expect($owner->refresh()->status)->toBe(MembershipStatus::ReadOnly);

        $this->travelTo('2027-02-01 08:00:00');
        $this->artisan('members:radiation-expiry')->assertSuccessful();
        expect($owner->refresh()->status)->toBe(MembershipStatus::Disabled);
    });

    it('RG-ADH-12 valide la date : obligatoire, au format, après aujourd\'hui, après le terme actuel, dans la durée de conservation (422)', function () {
        $this->travelTo('2026-12-01 10:00:00');
        $manager = accessManager();
        ['member' => $member, 'accesses' => [$owner]] = radiatedWithReadOnlyAccesses($manager, '2027-03-31');

        extendAccess($manager, $member, null)->assertUnprocessable()->assertJsonValidationErrors(['until']);
        extendAccess($manager, $member, '31/03/2027')->assertUnprocessable()->assertJsonValidationErrors(['until']);
        extendAccess($manager, $member, '2026-12-01')->assertUnprocessable()->assertJsonPath('errors.until.0', __('members.accesses.until_after_today'));
        extendAccess($manager, $member, '2027-03-31')->assertUnprocessable()->assertJsonPath('errors.until.0', __('members.accesses.until_after_current', ['date' => '31/03/2027']));
        extendAccess($manager, $member, '2036-12-02')->assertUnprocessable()->assertJsonPath('errors.until.0', __('members.accesses.until_beyond_retention', ['date' => '01/12/2036']));
        extendAccess($manager, $member, '2036-12-01')->assertOk();

        expect($owner->refresh()->read_only_until?->toDateString())->toBe('2036-12-01');
    });

    it('RG-ADH-12 refuse un dossier sans accès en consultation : actif, ou dont la consultation est déjà fermée (409)', function () {
        $this->travelTo('2026-12-01 10:00:00');
        $manager = accessManager();
        $active = accessMember($manager);
        inviteAccess($manager, $active)->assertCreated();

        extendAccess($manager, $active, '2027-06-30')->assertStatus(409)->assertJsonPath('code', 'no_read_only_access');

        ['member' => $radiated, 'accesses' => $accesses] = radiatedWithReadOnlyAccesses($manager, '2026-11-30');
        $this->artisan('members:radiation-expiry')->assertSuccessful();
        extendAccess($manager, $radiated, '2027-06-30')->assertStatus(409)->assertJsonPath('code', 'no_read_only_access');
        expect($accesses[0]->refresh()->status)->toBe(MembershipStatus::Disabled);
    });

    it('RG-ADH-12 réserve la prolongation au gérant (403 pour chaque autre profil du centre) ; 404 hors du centre', function () {
        $this->travelTo('2026-12-01 10:00:00');
        $manager = accessManager();
        ['member' => $member, 'accesses' => [$owner]] = radiatedWithReadOnlyAccesses($manager, '2026-12-20');

        foreach ([Role::CgaAccountantExpert, Role::CgaAccountant, Role::CgaLegal, Role::CgaTaxAdvisor, Role::CgaBillingOfficer, Role::CgaTrainer, Role::CgaSecretary] as $role) {
            $agent = Membership::factory()->role($role)->create(['organization_id' => $manager->organization_id]);
            extendAccess($agent, $member, '2027-06-30')->assertForbidden();
            inSpace($agent)->getJson("/api/v1/cga/members/{$member->id}/accesses")->assertOk()->assertJsonPath('data.0.can.extend_read_only', false);
        }

        // Un dossier d'un autre CGA : introuvable (02-TRD §4.3).
        extendAccess(accessManager(), $member, '2027-06-30')->assertNotFound();
        expect($owner->refresh()->read_only_until?->toDateString())->toBe('2026-12-20');
    });
});
