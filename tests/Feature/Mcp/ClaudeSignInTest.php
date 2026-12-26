<?php

use App\Models\Customer;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    usePassportTestKeys();
    $this->withoutVite();
});

const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

/**
 * @return array<string, mixed>
 */
function listToolsMessage(): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []];
}

it('tells a signed-out client where to sign in', function () {
    $response = $this->postJson('/mcp/admin', listToolsMessage())->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))
        ->toContain('resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp/admin').'"');

    $this->getJson('/.well-known/oauth-protected-resource/mcp/admin')
        ->assertOk()->assertJsonPath('resource', url('/mcp/admin'));
    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()->assertJsonPath('code_challenge_methods_supported', ['S256']);
});

it('only registers clients that return to Claude', function () {
    $this->postJson('/oauth/register', ['client_name' => 'Evil', 'redirect_uris' => ['https://claude.ai.evil.example/cb']])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
});

it('signs a staff member in end to end, and refreshes', function () {
    $staff = User::factory()->create();
    $staff->assignRole('super_admin');

    $clientId = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [CLAUDE_CALLBACK]])
        ->assertCreated()->json('client_id');

    $verifier = Str::random(64);
    $authorize = '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => CLAUDE_CALLBACK,
        'scope' => 'mcp:use',
        'state' => 'abc',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]);

    $this->get($authorize)->assertRedirect(route('login'));

    $authToken = null;
    $this->actingAs($staff)->get($authorize)->assertOk()->assertInertia(
        function (AssertableInertia $page) use (&$authToken, $staff) {
            $page->component('auth/connect-claude')->where('redirectHost', 'claude.ai')->where('email', $staff->email);
            $authToken = $page->toArray()['props']['authToken'];
        },
    );

    $location = $this->post('/oauth/authorize', ['client_id' => $clientId, 'auth_token' => $authToken])
        ->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith(CLAUDE_CALLBACK.'?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $callback);

    $tokens = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => CLAUDE_CALLBACK,
        'code' => $callback['code'],
        'code_verifier' => $verifier,
    ])->assertOk()->json();

    $this->app['auth']->forgetGuards();
    $this->withToken($tokens['access_token'])->postJson('/mcp/admin', listToolsMessage())
        ->assertOk()->assertJsonCount(6, 'result.tools');

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => $tokens['refresh_token'],
    ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
});

it('opens the consent page as a full page visit after an Inertia login', function () {
    $this->actingAs(User::factory()->create())
        ->get('/oauth/authorize?client_id=x', ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', url('/oauth/authorize?client_id=x'));
});

it('rejects tokens without the connector scope, and customer tokens', function () {
    Passport::actingAs(User::factory()->create(), [], 'api');
    $this->postJson('/mcp/admin', listToolsMessage())->assertForbidden();

    $this->app['auth']->forgetGuards();
    $customerToken = Customer::factory()->create()->createToken('web')->plainTextToken;
    $this->withToken($customerToken)->postJson('/mcp/admin', listToolsMessage())->assertUnauthorized();
});
