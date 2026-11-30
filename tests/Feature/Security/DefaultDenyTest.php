<?php

use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Permissions\PermissionCatalog;
use App\Domain\Users\Permissions\PermissionResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

/*
 * Refus par défaut (02-TRD §6.7, A01 « chaque rôle × chaque route » ; étape 9.3) : connecté dans chaque espace
 * (CNCGA, CGA, adhérent) avec un compte privé de tous ses droits, chaque route /api/v1 sans paramètre répond 403
 * ou 404, sauf celles de la liste ci-dessous, ouvertes à toute personne de l'espace par conception. Une route
 * ajoutée sans contrôle de droit fait échouer ce test. Les routes qui désignent un objet sont couvertes par le
 * test de cloisonnement (TenantIsolationTest) et par les tests de chaque fonctionnalité.
 */

/** Routes personnelles et lectures communes, ouvertes dans tout espace. */
const OPEN_EVERYWHERE = [
    // Compte de la personne connectée (F-AUTH-04, 05) et ses notifications (RG-NOT-01).
    'GET /api/v1/me', 'PATCH /api/v1/me', 'PATCH /api/v1/me/preferences', 'POST /api/v1/me/password',
    'POST /api/v1/me/phone', 'POST /api/v1/me/phone/code', 'POST /api/v1/me/space',
    'GET /api/v1/me/notifications', 'POST /api/v1/me/notifications/read-all', 'POST /api/v1/auth/logout',
    // Référentiels nationaux : lecture pour tous (06-IMPLEMENTATION-PLAN étape 1.1).
    'GET /api/v1/referentials/communes', 'GET /api/v1/referentials/holidays', 'GET /api/v1/referentials/national-references',
    'GET /api/v1/referentials/regional-directorates', 'GET /api/v1/referentials/sectors', 'GET /api/v1/referentials/tax-offices',
];

/** Routes ouvertes à toute personne d'un espace donné. */
const OPEN_IN_SPACE = [
    'cncga' => [
        // Tableau de bord et « Actualiser » : tout agent du CNCGA, chaque bloc suivant son droit (décision 0016).
        'GET /api/v1/network/dashboard', 'POST /api/v1/network/statistics/refresh',
    ],
    'cga' => [
        // Tableau de bord et « Actualiser » : tout agent d'un CGA (décision 0016).
        'GET /api/v1/cga/dashboard', 'POST /api/v1/cga/statistics/refresh',
        // Annonces reçues, formations ouvertes à l'agent et ses inscriptions (M11, M12).
        'GET /api/v1/me/announcements', 'GET /api/v1/me/trainings', 'GET /api/v1/me/training-registrations',
        // Journal des accès techniques à ses données (RG-SEC-04) : « un CGA peut l'obtenir », rôle non précisé
        // par le PRD (point ouvert de la revue OWASP du lot 9) ; refusé aux adhérents.
        'GET /api/v1/cga/support-access-logs', 'GET /api/v1/cga/support-access-logs/export',
    ],
    'member' => [
        // Accueil et tableau de bord de l'adhérent dans son espace (F-DSH-03), annonces reçues (F-COM-01).
        'GET /api/v1/member/home', 'GET /api/v1/member/dashboard', 'GET /api/v1/me/announcements',
    ],
];

/**
 * Routes /api/v1 sans paramètre qui exigent une session.
 *
 * @return list<RouteDefinition>
 */
function authenticatedRoutesWithoutParameters(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        static fn (RouteDefinition $route): bool => str_starts_with($route->uri(), 'api/v1/')
            && $route->parameterNames() === []
            && in_array('auth', $route->gatherMiddleware(), true),
    ));
}

it('02-TRD §6.7 A01 : un compte privé de tous ses droits n\'obtient rien hors des routes ouvertes à son espace', function () {
    // Résolution des droits qui refuse tout : rôle, surcharges et ajustements ignorés.
    app()->instance(PermissionResolver::class, new class(app(PermissionCatalog::class), app(Cache::class)) extends PermissionResolver
    {
        public function resolve(Membership $membership): array
        {
            return array_map(static fn (): bool => false, parent::resolve($membership));
        }
    });

    $cga = Organization::factory()->create();
    $spaces = [
        'cncga' => Membership::factory()->role(Role::CncgaViewer)->create(['organization_id' => Organization::factory()->cncga()->create()->id]),
        'cga' => Membership::factory()->role(Role::CgaSecretary)->create(['organization_id' => $cga->id]),
        'member' => Membership::factory()->role(Role::MemberUser)->create(['organization_id' => $cga->id, 'member_id' => Member::factory()->active()->create(['organization_id' => $cga->id])->id]),
    ];

    $checked = 0;
    foreach (authenticatedRoutesWithoutParameters() as $route) {
        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
            $signature = "{$method} /{$route->uri()}";
            foreach ($spaces as $space => $membership) {
                if (in_array($signature, [...OPEN_EVERYWHERE, ...OPEN_IN_SPACE[$space]], true)) {
                    continue;
                }
                $status = test()->actingAs($membership->user)
                    ->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'])
                    ->withSession([TenantContext::SESSION_KEY => $membership->id])
                    ->json($method, '/'.$route->uri())
                    ->getStatusCode();

                expect($status)->toBeIn([403, 404], "{$signature} a répondu {$status} à un compte {$space} sans aucun droit.");
                $checked++;
            }
        }
    }

    expect($checked)->toBeGreaterThan(300);
});

it('ne garde dans la liste des routes ouvertes que des routes existantes', function () {
    $existing = [];
    foreach (authenticatedRoutesWithoutParameters() as $route) {
        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
            $existing[] = "{$method} /{$route->uri()}";
        }
    }

    expect(array_diff([...OPEN_EVERYWHERE, ...array_merge(...array_values(OPEN_IN_SPACE))], $existing))->toBe([]);
});
