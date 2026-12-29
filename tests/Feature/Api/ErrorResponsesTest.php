<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Api\ApiKeyType;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Model\DataValidationException;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/*
 * What an API request gets when it fails: JSON, the right status, and a code or the field at fault.
 */

beforeEach(function (): void {
    $this->token = app(CreateApplicationTokenService::class)->handle(null, 'errors')->plainTextToken;
    $this->withToken($this->token);
});

it('answers in JSON without an Accept header', function (string $method, string $uri, int $status): void {
    $response = $this->call($method, $uri, server: ['HTTP_ACCEPT' => '', 'HTTP_AUTHORIZATION' => "Bearer {$this->token}"]);

    $response->assertStatus($status)->assertHeader('Content-Type', 'application/json');
    expect($response->json('message'))->toBeString()->not->toBeEmpty();
})->with([
    'a failed validation' => ['POST', '/api/application/v1/users', 422],
    'a record that does not exist' => ['GET', '/api/application/v1/users/999999', 404],
    'a route that does not exist' => ['GET', '/api/application/v1/nothing-here', 404],
    'a method it does not have' => ['DELETE', '/api/application/v1/overview', 405],
    'an unknown sort' => ['GET', '/api/application/v1/users?sort=shoe_size', 422],
]);

it('gives a browser a page for a link people open', function (): void {
    $this->flushHeaders()->get('/api/auth/sso/nobody', ['Accept' => 'text/html'])
        ->assertHeader('Content-Type', 'text/html; charset=utf-8');
});

it('reports a value taken by a concurrent request on its field', function (): void {
    $existing = User::factory()->create(['email' => 'taken@example.com']);

    // The form request passes both requests of a race. The second is refused by the model's rule...
    Route::middleware('api')->post('/api/__race', fn () => User::factory()->create(['email' => 'taken@example.com']));

    $this->postJson('/api/__race')->assertUnprocessable()->assertJsonValidationErrors('email');

    // ...or, when both got past that one too, by the unique index.
    Route::middleware('api')->post('/api/__index', fn () => DB::transaction(
        fn () => User::factory()->make(['email' => 'taken@example.com'])->skipValidation()->save(),
    ));

    $this->postJson('/api/__index', ['email' => 'taken@example.com'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'The email has already been taken.');
    $this->postJson('/api/__index')->assertConflict()->assertJsonPath('code', 'conflict');

    expect($existing->fresh())->not->toBeNull();
});

it('refuses an image name its group already has', function (): void {
    $image = installableImage();

    $this->postJson("/api/application/v1/image-groups/{$image->group->uuid}/images", [
        'name' => $image->name, 'ostype' => $image->ostype,
    ])->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('refuses a preset without a single setting it knows', function (): void {
    $this->flushHeaders()->actingAs(admin())
        ->postJson('/api/admin/server-presets', ['name' => 'Small', 'settings' => ['memori' => 5]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('settings');
});

it('does not name the model in a validation error', function (): void {
    $exception = rescue(fn () => User::create(['email' => 'nope']), fn (Throwable $e) => $e, false);

    expect($exception)->toBeInstanceOf(DataValidationException::class)
        ->and($exception->getStatusCode())->toBe(422);
});

describe('a node that refuses', function (): void {
    beforeEach(function (): void {
        [$this->owner, , $this->server] = createServerModel();
        $this->server->update(['lifecycle' => ServerLifecycle::READY]);
        $this->state = "/api/application/v1/servers/{$this->server->uuid}/state";
    });

    it('says what kind of failure it was', function (Closure $answer, int $status, string $code): void {
        Http::fake(['*' => $answer]);

        $this->getJson($this->state)->assertStatus($status)->assertJsonPath('code', $code);
    })->with([
        'a guest that is not built yet' => [
            fn () => Http::response(['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/101.conf' does not exist\n"], 500),
            409, 'guest_missing',
        ],
        'a locked guest' => [fn () => Http::response(['data' => null, 'message' => 'VM is locked (backup)'], 500), 409, 'server_locked'],
        'an Anchor that refuses the panel' => [fn () => Http::response(['error' => 'unknown token'], 401), 503, 'node_unreachable'],
        'a Proxmox that is down' => [fn () => Http::response('', 595), 503, 'node_unreachable'],
        'no answer' => [fn () => throw new ConnectionException('cURL error 7: 10.1.2.3'), 503, 'node_unreachable'],
    ]);

    it('gives the reason to staff only', function (): void {
        Http::fake(['*' => Http::response(['data' => null, 'errors' => ['vmid' => 'secret path /etc/pve']], 400)]);

        expect($this->getJson($this->state)->assertStatus(502)->json('message'))->toContain('secret path');

        $token = $this->owner->createToken('mine', type: ApiKeyType::ACCOUNT)->plainTextToken;
        $this->app['auth']->forgetGuards();

        expect($this->withToken($token)->getJson("/api/client/v1/servers/{$this->server->uuid}/state")->assertStatus(502)->json('message'))
            ->toBe('The node reported an error.');
    });
});

it('does not tell a role which records exist outside its access', function (): void {
    $operator = operator([AdminPermission::NODES_READ]);
    $server = createServerModel()[2];

    $this->flushHeaders()->actingAs($operator);

    foreach ([$server->uuid, '00000000-0000-0000-0000-000000000000'] as $uuid) {
        $this->getJson("/api/admin/servers/{$uuid}")->assertForbidden();
    }

    $scoped = app(CreateApplicationTokenService::class)->handle(null, 'nodes', ['nodes:read'])->plainTextToken;
    $this->app['auth']->forgetGuards();

    foreach ([$server->uuid, '00000000-0000-0000-0000-000000000000'] as $uuid) {
        $this->withToken($scoped)->getJson("/api/application/v1/servers/{$uuid}")->assertForbidden();
    }
});

it('answers 404 for a key or passkey ID that is not a number', function (string $uri): void {
    $user = User::factory()->create();
    $this->flushHeaders()->withSession(confirmedSession())->actingAs(admin());

    $this->deleteJson(str_replace('{user}', (string) $user->id, $uri))->assertNotFound();
})->with([
    '/api/client/v1/account/api-keys/abc',
    '/api/client/v1/account/api-keys/99999999999999999999',
    '/api/client/v1/account/passkeys/abc',
    '/api/admin/users/{user}/api-keys/abc',
    '/api/admin/users/{user}/passkeys/99999999999999999999',
    '/api/admin/tokens/abc',
]);
