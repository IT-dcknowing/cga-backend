<?php

use App\Domain\Audit\Models\ActivityLog;
use App\Domain\Members\Enums\FlowApp;
use App\Domain\Members\Flow\FlowClient;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\UserPermissionOverride;
use App\Support\Http\Exceptions\ExternalServiceException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/*
 * Lien d'accès dans une application Flow (décision 0025, « Suivi des adhérents ») :
 * GET /api/v1/flow/{app}/{flowId}/link. Selon `app` (rhflow, sellflow ou comptaflow), le serveur appelle le service
 * de l'application sur cga_connect/link/{flowId}, l'identifiant étant transmis tel quel, sans recherche en base, et
 * renvoie le lien que l'application donne en texte brut. Aucun appel réseau réel : Http::fake.
 */

/** Adresses fictives des services (domaine réservé aux tests, jamais résolu). */
const FLOW_BASE_URLS = [
    'rhflow' => 'https://rhflow.flow.test',
    'sellflow' => 'https://sellflow.flow.test',
    'comptaflow' => 'https://comptaflow.flow.test',
];

beforeEach(function () {
    Http::preventStrayRequests();
    config(['integrations.flow.base_urls' => FLOW_BASE_URLS]);
});

function flowAgent(Role $role = Role::CgaManager, ?string $organizationId = null): Membership
{
    return Membership::factory()->role($role)->create($organizationId === null ? [] : ['organization_id' => $organizationId]);
}

/** Retire le droit « Voir les adhérents » à un agent (habilitation par utilisateur, RG-ROLE-07). */
function flowAgentWithoutMembersView(Membership $agent): Membership
{
    app(TenantContext::class)->runAs($agent, function () use ($agent): void {
        $override = new UserPermissionOverride;
        $override->membership_id = $agent->id;
        $override->permission = 'members.view';
        $override->granted = false;
        $override->updated_by = $agent->user_id;
        $override->save();
    });

    return $agent;
}

function flowLinkOf(Membership $agent, string $app, string $flowId): TestResponse
{
    return inSpace($agent)->getJson("/api/v1/flow/{$app}/".rawurlencode($flowId).'/link');
}

function flowLinkFor(string $app): string
{
    return FLOW_BASE_URLS[$app].'/espace/acces?jeton=abc123';
}

function fakeFlow(string $app, ?string $body = null, int $status = 200): void
{
    Http::fake([FLOW_BASE_URLS[$app].'/cga_connect/link/*' => Http::response($body ?? flowLinkFor($app), $status, ['Content-Type' => 'text/plain'])]);
}

it('appelle le service de l\'application demandée avec l\'identifiant reçu et renvoie le lien obtenu, action journalisée', function (string $app) {
    fakeFlow($app, flowLinkFor($app)."\n");
    $manager = flowAgent();

    $response = flowLinkOf($manager, $app, 'ID-42')
        ->assertOk()
        ->assertExactJson(['data' => ['app' => $app, 'link' => flowLinkFor($app)]]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === FLOW_BASE_URLS[$app].'/cga_connect/link/ID-42'
        && ! $request->hasHeader('Authorization'));

    $log = ActivityLog::query()->where('request_id', $response->headers->get('X-Request-Id'))->sole();
    expect($log->action)->toBe('members.flow.link')
        ->and($log->result->value)->toBe('success')
        ->and($log->organization_id)->toBe($manager->organization_id);
})->with(['rhflow', 'sellflow', 'comptaflow']);

it('écrit le lien généré dans le journal applicatif (Log::info)', function () {
    fakeFlow('rhflow');
    Log::spy();

    flowLinkOf(flowAgent(), 'rhflow', '1')->assertOk();

    Log::shouldHaveReceived('info')->once()->with('Lien Flow généré', ['app' => 'rhflow', 'flow_id' => '1', 'link' => flowLinkFor('rhflow')]);
});

it('en cas d\'erreur, écrit au journal l\'adresse appelée, le statut et la réponse du service (Log::info)', function () {
    fakeFlow('comptaflow', 'Not Found', 404);
    Log::spy();

    flowLinkOf(flowAgent(), 'comptaflow', 'CPT-1')->assertStatus(502);

    Log::shouldHaveReceived('info')->once()->with('Réponse inattendue du service Flow', [
        'app' => 'comptaflow',
        'url' => FLOW_BASE_URLS['comptaflow'].'/cga_connect/link/CPT-1',
        'status' => 404,
        'body' => 'Not Found',
    ]);
    Log::shouldNotHaveReceived('info', ['Lien Flow généré', Mockery::any()]);
});

it('en cas d\'erreur de connexion ou d\'appel, écrit au journal l\'adresse appelée et l\'erreur (Log::info)', function (Closure $fake, string $message, string $error) {
    $fake();
    Log::spy();

    flowLinkOf(flowAgent(), 'sellflow', 'SELL-1')->assertStatus(502);

    Log::shouldHaveReceived('info')->once()->with($message, [
        'app' => 'sellflow',
        'url' => FLOW_BASE_URLS['sellflow'].'/cga_connect/link/SELL-1',
        'error' => $error,
    ]);
})->with([
    'injoignable' => [fn () => Http::fake(fn () => throw new ConnectionException('délai dépassé')), 'Service Flow injoignable', 'délai dépassé'],
    'autre erreur' => [fn () => Http::fake(fn () => throw new RuntimeException('erreur interne')), 'Erreur d\'appel du service Flow', 'erreur interne'],
]);

it('adresse du service non réglée : écrite au journal (Log::info)', function () {
    config(['integrations.flow.base_urls.rhflow' => 'rhflow.flow.test']);
    Log::spy();

    flowLinkOf(flowAgent(), 'rhflow', '1')->assertStatus(502);

    Log::shouldHaveReceived('info')->once()->with('Adresse du service Flow non réglée', ['app' => 'rhflow', 'base_url' => 'rhflow.flow.test']);
});

it('transmet l\'identifiant tel quel, sans recherche en base : aucun dossier n\'a besoin de le porter', function () {
    fakeFlow('rhflow');
    $manager = flowAgent();
    // Un dossier du centre porte un autre identifiant RH Flow : il n'est pas consulté.
    Member::factory()->active()->create(['organization_id' => $manager->organization_id, 'rhflow_id' => 'RH-1']);

    DB::enableQueryLog();
    flowLinkOf($manager, 'rhflow', 'RH-INCONNU')->assertOk()->assertJsonPath('data.link', flowLinkFor('rhflow'));
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->filter(fn (string $query): bool => preg_match('/\bmembers\b/', $query) === 1))->toBeEmpty();
    Http::assertSent(fn (Request $request): bool => $request->url() === FLOW_BASE_URLS['rhflow'].'/cga_connect/link/RH-INCONNU');
});

it('404 pour une application inconnue (Legal Flow n\'est pas relié), sans appel', function (string $app) {
    flowLinkOf(flowAgent(), $app, 'X-1')->assertNotFound();

    Http::assertNothingSent();
})->with(['legalflow', 'RHFLOW', 'rh_flow', 'autre']);

it('404 pour un identifiant de plus de 100 caractères, refusé par la route, sans appel', function () {
    flowLinkOf(flowAgent(), 'rhflow', str_repeat('R', 101))->assertNotFound();

    Http::assertNothingSent();
});

it('encode l\'identifiant dans l\'adresse appelée et tolère une adresse de service terminée par « / »', function () {
    config(['integrations.flow.base_urls.rhflow' => FLOW_BASE_URLS['rhflow'].'/']);
    fakeFlow('rhflow');

    flowLinkOf(flowAgent(), 'rhflow', 'RH 42?x=1')->assertOk()->assertJsonPath('data.link', flowLinkFor('rhflow'));

    Http::assertSent(fn (Request $request): bool => $request->url() === FLOW_BASE_URLS['rhflow'].'/cga_connect/link/RH%2042%3Fx%3D1');
});

it('tout agent du CGA qui voit les adhérents obtient le lien (droit « Voir les adhérents »)', function (Role $role) {
    fakeFlow('rhflow');

    flowLinkOf(flowAgent($role), 'rhflow', 'RH-42')->assertOk()->assertJsonPath('data.link', flowLinkFor('rhflow'));
})->with([
    'gérant' => [Role::CgaManager],
    'expert-comptable' => [Role::CgaAccountantExpert],
    'comptable' => [Role::CgaAccountant],
    'juriste' => [Role::CgaLegal],
    'fiscaliste' => [Role::CgaTaxAdvisor],
    'chargé des cotisations' => [Role::CgaBillingOfficer],
    'formateur' => [Role::CgaTrainer],
    'secrétaire' => [Role::CgaSecretary],
]);

it('RG-ROLE-07 · 403 pour un agent à qui le droit « Voir les adhérents » est retiré, sans appel', function () {
    $agent = flowAgentWithoutMembersView(flowAgent(Role::CgaAccountant));

    flowLinkOf($agent, 'rhflow', 'RH-42')->assertForbidden();

    Http::assertNothingSent();
});

it('refuse les espaces CNCGA et adhérent, et une personne sans session, sans appel', function () {
    $manager = flowAgent();

    expect(flowLinkOf(flowAgent(Role::CncgaPresident), 'rhflow', 'RH-42')->getStatusCode())->toBeIn([403, 404])
        ->and(flowLinkOf(flowAgent(Role::MemberOwner, $manager->organization_id), 'rhflow', 'RH-42')->getStatusCode())->toBeIn([403, 404]);
    $this->flushSession();
    auth()->forgetGuards();
    $this->getJson('/api/v1/flow/rhflow/RH-42/link')->assertUnauthorized();

    Http::assertNothingSent();
});

it('502 si l\'application est en erreur, injoignable, ou ne renvoie pas un lien web — sans jamais rendre sa réponse', function (Closure $fake) {
    $fake();

    $response = flowLinkOf(flowAgent(), 'rhflow', 'RH-42')
        ->assertStatus(502)
        ->assertJsonPath('code', 'external_service_unavailable');

    expect($response->getContent())->not->toContain('javascript')->not->toContain('erreur interne');
})->with([
    'erreur 500' => [fn () => fakeFlow('rhflow', 'erreur interne', 500)],
    'identifiant inconnu de l\'application' => [fn () => fakeFlow('rhflow', 'introuvable', 404)],
    'réponse vide' => [fn () => fakeFlow('rhflow', '')],
    'texte qui n\'est pas un lien' => [fn () => fakeFlow('rhflow', 'erreur interne')],
    'lien javascript:' => [fn () => fakeFlow('rhflow', 'javascript:alert(1)')],
    'lien d\'un autre protocole' => [fn () => fakeFlow('rhflow', 'ftp://rhflow.flow.test/espace')],
    'lien trop long' => [fn () => fakeFlow('rhflow', 'https://rhflow.flow.test/'.str_repeat('a', 2100))],
    'service injoignable' => [fn () => Http::fake(fn () => throw new ConnectionException('délai dépassé'))],
    'autre erreur d\'appel' => [fn () => Http::fake(fn () => throw new RuntimeException('erreur interne'))],
]);

it('502 sans appel quand l\'adresse du service n\'est pas réglée ou n\'est pas une adresse web', function (?string $baseUrl) {
    config(['integrations.flow.base_urls.comptaflow' => $baseUrl]);

    flowLinkOf(flowAgent(), 'comptaflow', 'CPT-42')->assertStatus(502)->assertJsonPath('code', 'external_service_unavailable');

    Http::assertNothingSent();
})->with([
    'absente' => [null],
    'vide' => [''],
    'sans protocole' => ['comptaflow.flow.test'],
    'autre protocole' => ['file:///etc'],
]);

it('l\'erreur d\'appel est signalée au journal sans le lien ni la réponse du service', function () {
    fakeFlow('sellflow', 'javascript:alert(1)');

    try {
        app(FlowClient::class)->link(FlowApp::SellFlow, 'SELL-42');
        $this->fail('Une ExternalServiceException était attendue.');
    } catch (ExternalServiceException $exception) {
        expect($exception->service)->toBe('sellflow')
            ->and((string) $exception->providerResponse)->toContain('HTTP 200')->not->toContain('javascript');
    }
});

it('décision 0025 · la liste et la fiche des adhérents renvoient les identifiants Flow du dossier, pour les boutons « Accéder »', function () {
    $manager = flowAgent();
    $member = Member::factory()->active()->create([
        'organization_id' => $manager->organization_id,
        'rhflow_id' => '1',
        'sellflow_id' => 'SELL-1',
        'comptaflow_id' => null,
    ]);
    $expected = ['rhflow_id' => '1', 'sellflow_id' => 'SELL-1', 'comptaflow_id' => null];

    $listed = collect(inSpace($manager)->getJson('/api/v1/cga/members')->assertOk()->json('data'))->firstWhere('id', $member->id);
    expect(array_intersect_key($listed, $expected))->toBe($expected);

    $shown = inSpace($manager)->getJson("/api/v1/cga/members/{$member->id}")->assertOk()->json('data');
    expect(array_intersect_key($shown, $expected))->toBe($expected);
});

it('décision 0025 · un identifiant Flow désigne au plus un dossier par centre, et peut se retrouver dans un autre centre', function (string $column) {
    $first = Organization::factory()->create();
    $second = Organization::factory()->create();

    Member::factory()->create(['organization_id' => $first->id, $column => 'FLOW-1']);
    Member::factory()->create(['organization_id' => $second->id, $column => 'FLOW-1']);
    Member::factory()->create(['organization_id' => $first->id, $column => null]);
    Member::factory()->create(['organization_id' => $first->id, $column => null]);

    expect(fn () => Member::factory()->create(['organization_id' => $first->id, $column => 'FLOW-1']))->toThrow(QueryException::class);
})->with(['rhflow_id', 'comptaflow_id', 'sellflow_id']);
