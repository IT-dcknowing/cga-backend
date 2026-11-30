<?php

use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Platform\Actions\RecordPlatformAccess;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;

function createTestUserWithRole(Role $role, ?Organization $org = null): array
{
    $org = $org ?? Organization::factory()->create([
        'name' => 'CGA Test Access '.uniqid(),
        'type' => $role->organizationType(),
        'sigle' => 'CTA',
        'email' => 'cga-test-'.uniqid().'@example.ci',
        'phone_1' => '+22501020304',
        'address' => 'Abidjan',
        'city' => 'Abidjan',
    ]);

    $user = User::factory()->create();

    $membership = Membership::factory()->role($role)->create([
        'user_id' => $user->id,
        'organization_id' => $org->id,
        'status' => MembershipStatus::Active,
    ]);

    return [$user, $membership, $org];
}

test('RG-SEC-04 : seul platform_admin peut consigner un acces support technique', function (): void {
    [$admin, $adminMem, $platformOrg] = createTestUserWithRole(Role::PlatformAdmin);
    [$cgaUser, $cgaMem, $cgaOrg] = createTestUserWithRole(Role::CgaManager);

    // Non autorisé avec un rôle CGA
    $response = inSpace($cgaMem)
        ->postJson('/api/v1/platform/access-logs', [
            'organization_id' => $cgaOrg->id,
            'reason' => 'Maintenance urgente de la base',
        ]);

    $response->assertStatus(403);

    // Autorisé avec platform_admin
    $responseAdmin = inSpace($adminMem)
        ->postJson('/api/v1/platform/access-logs', [
            'organization_id' => $cgaOrg->id,
            'reason' => 'Assistance technique sur la facture FNE',
            'route' => '/cga/invoices/123',
        ]);

    $responseAdmin->assertStatus(201)
        ->assertJsonPath('data.organization_id', $cgaOrg->id)
        ->assertJsonPath('data.reason', 'Assistance technique sur la facture FNE');

    $this->assertDatabaseHas('platform_access_logs', [
        'organization_id' => $cgaOrg->id,
        'admin_user_id' => $admin->id,
        'reason' => 'Assistance technique sur la facture FNE',
    ]);
});

test('RG-SEC-04 : un CGA peut consulter et exporter le journal des acces techniques a ses donnees', function (): void {
    [$admin, $adminMem, $platformOrg] = createTestUserWithRole(Role::PlatformAdmin);
    [$cgaUser, $cgaMem, $cgaOrg] = createTestUserWithRole(Role::CgaManager);
    [$otherUser, $otherMem, $otherOrg] = createTestUserWithRole(Role::CgaManager);

    $action = app(RecordPlatformAccess::class);
    $action->execute($admin, $cgaOrg, 'Diagnostic comptable', '/cga/members', now()->toImmutable());
    $action->execute($admin, $otherOrg, 'Autre diagnostic chez un confrère', '/cga/reports', now()->toImmutable());

    // Le CGA consulte ses logs
    $response = inSpace($cgaMem)
        ->getJson('/api/v1/cga/support-access-logs');

    $response->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.reason', 'Diagnostic comptable')
        ->assertJsonPath('data.0.admin_name', $admin->fullName());

    // Le CGA exporte son journal en CSV
    $exportResponse = inSpace($cgaMem)
        ->get('/api/v1/cga/support-access-logs/export');

    $exportResponse->assertStatus(200);
    expect($exportResponse->headers->get('content-type'))->toContain('text/csv');
    expect($exportResponse->streamedContent())->toContain('Diagnostic comptable')->toContain($admin->fullName());
    expect($exportResponse->streamedContent())->not->toContain('Autre diagnostic chez un confrère');
});

test('RG-SEC-04 et 02-TRD §6.7 : l\'administrateur filtre le journal par CGA ; filtre et pagination valides', function (): void {
    [$admin, $adminMem] = createTestUserWithRole(Role::PlatformAdmin);
    [, , $cgaOrg] = createTestUserWithRole(Role::CgaManager);
    [, , $otherOrg] = createTestUserWithRole(Role::CgaManager);
    app(RecordPlatformAccess::class)->execute($admin, $cgaOrg, 'Diagnostic comptable', '/cga/members', now()->toImmutable());
    app(RecordPlatformAccess::class)->execute($admin, $otherOrg, 'Autre diagnostic', '/cga/reports', now()->toImmutable());

    inSpace($adminMem)->getJson('/api/v1/platform/access-logs?organization_id='.$cgaOrg->id.'&per_page=10')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.organization_name', $cgaOrg->name)
        ->assertJsonPath('data.0.admin_name', $admin->fullName());
    inSpace($adminMem)->getJson('/api/v1/platform/access-logs')->assertOk()->assertJsonCount(2, 'data');
    inSpace($adminMem)->getJson('/api/v1/platform/access-logs?organization_id=pas-un-ulid&per_page=100000')
        ->assertUnprocessable()->assertJsonValidationErrors(['organization_id', 'per_page']);
});

test('RG-SEC-04 et 02-TRD §6.7 A01 : un adherent du CGA n\'obtient pas le journal des acces techniques', function (): void {
    [$admin] = createTestUserWithRole(Role::PlatformAdmin);
    [, , $cgaOrg] = createTestUserWithRole(Role::CgaManager);
    app(RecordPlatformAccess::class)->execute($admin, $cgaOrg, 'Diagnostic comptable', '/cga/members', now()->toImmutable());
    $member = Membership::factory()->role(Role::MemberOwner)->create(['organization_id' => $cgaOrg->id, 'member_id' => Member::factory()->active()->create(['organization_id' => $cgaOrg->id])->id]);

    inSpace($member)->getJson('/api/v1/cga/support-access-logs')->assertForbidden();
    inSpace($member)->get('/api/v1/cga/support-access-logs/export')->assertForbidden();
});

test('02-TRD §6.7 A05 : un motif qui commence par = n\'est pas une formule dans le journal exporte', function (): void {
    [$admin] = createTestUserWithRole(Role::PlatformAdmin);
    [, $cgaMem, $cgaOrg] = createTestUserWithRole(Role::CgaManager);
    app(RecordPlatformAccess::class)->execute($admin, $cgaOrg, '=HYPERLINK("http://pirate.example")', '/cga/members', now()->toImmutable());

    expect(inSpace($cgaMem)->get('/api/v1/cga/support-access-logs/export')->streamedContent())
        ->toContain('"\'=HYPERLINK(""http://pirate.example"")"');
});
