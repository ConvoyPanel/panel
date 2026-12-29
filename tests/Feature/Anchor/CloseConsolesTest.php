<?php

use App\Enums\Server\ConsoleType;
use App\Enums\Server\ServerPermission;
use App\Enums\Server\SuspensionAction;
use App\Jobs\Node\CloseConsolesJob;
use App\Models\Node;
use App\Models\SessionRecord;
use App\Models\User;
use App\Services\Anchor\AnchorConsoleClient;
use App\Services\Anchor\AnchorSessionService;
use App\Services\Auth\SessionRevocationService;
use App\Services\Servers\ServerOwnershipService;
use App\Services\Servers\ServerSuspensionService;
use App\Services\Users\UserSuspensionService;
use App\Support\Anchor\AnchorConsoleProtocol;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * A console token is checked once, when the console opens. When the access behind an open one
 * ends, the panel tells the agent to close it.
 */

beforeEach(function (): void {
    Queue::fake();
    [$this->owner, $this->node, $this->server] = createServerModel();
    enrolledForConsoles($this->node);
});

function enrolledForConsoles(Node $node, array $capabilities = [AnchorConsoleProtocol::CLOSE_CAPABILITY, AnchorProtocol::PVE_PROXY_CAPABILITY]): void
{
    $node->forceFill([
        'agent_uuid' => (string) Str::uuid(),
        'agent_secret' => str_repeat('k', 32),
        'agent_public_url' => 'https://anchor.example.com',
        'agent_enrolled_at' => now(),
        'agent_last_seen_at' => now(),
        'agent_protocol_min' => 1,
        'agent_protocol_max' => 1,
        'agent_capabilities' => $capabilities,
    ])->save();
}

/** What was asked to close, as [node id, selector]. */
function closed(): array
{
    return Queue::pushed(CloseConsolesJob::class)
        ->map(fn (CloseConsolesJob $job) => [$job->nodeId, $job->selector])
        ->all();
}

function consoleTokenClaims(string $token): array
{
    return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
}

it('names the sign-in in the console token, without its session id', function (): void {
    fakeProxmox();
    $create = fn (?string $session) => consoleTokenClaims(app(AnchorSessionService::class)
        ->create($this->server->fresh(), $this->owner, ConsoleType::NOVNC, $session)->token);

    expect($create('abc'))
        ->session->toBe(hash('sha256', 'abc'))
        ->sub->toBe($this->owner->uuid)
        ->and($create(null))->not->toHaveKey('session');
});

it('closes a session\'s consoles on every node that can when it is revoked', function (): void {
    $other = Node::factory()->create();
    enrolledForConsoles($other);
    enrolledForConsoles(Node::factory()->create(), []);

    $record = SessionRecord::query()->forceCreate(['session_id' => 'abc', 'user_id' => $this->owner->id, 'last_active_at' => now()]);
    app(SessionRevocationService::class)->revoke($record);

    $selector = ['session' => hash('sha256', 'abc')];
    expect(closed())->toEqualCanonicalizing([[$this->node->id, $selector], [$other->id, $selector]]);
});

it('closes them when the person signs out', function (): void {
    $this->actingAs($this->owner)->post('/api/auth/logout');

    expect(closed())->toHaveCount(1)
        ->and(closed()[0][1])->toHaveKey('session');
});

it('closes everything a suspended account has open', function (): void {
    $user = User::factory()->create();

    app(UserSuspensionService::class)->suspend($user);

    expect(closed())->toBe([[$this->node->id, ['subject' => $user->uuid]]]);
});

it('closes a server\'s consoles when it is suspended or changes hands', function (): void {
    Http::fake([
        '*/status/current' => Http::response(file_get_contents(base_path('tests/Fixtures/Repositories/Server/GetStoppedServerStatusData.json'))),
        '*/config' => Http::response(serverConfigFixture()),
        '*' => Http::response(['data' => 'upid']),
    ]);

    app(ServerSuspensionService::class)->toggle($this->server->fresh(), SuspensionAction::SUSPEND);
    app(ServerOwnershipService::class)->transfer($this->server, User::factory()->create());

    $selector = [$this->node->id, ['vm_id' => $this->server->vmid]];
    expect(closed())->toBe([$selector, $selector]);
});

it('closes a subuser\'s consoles on that server when they lose the console or the server', function (): void {
    $user = subuser($this->server, [ServerPermission::CONSOLE_SESSION, ServerPermission::BACKUP_READ]);
    $subuser = $this->server->subusers()->sole();
    $url = "/api/client/v1/servers/{$this->server->uuid}/subusers/{$subuser->getRouteKey()}";
    $selector = [$this->node->id, ['subject' => $user->uuid, 'vm_id' => $this->server->vmid]];

    $this->actingAs($this->owner)
        ->patchJson($url, ['permissions' => [ServerPermission::CONSOLE_SESSION->value]])->assertOk();
    expect(closed())->toBe([]);

    $this->patchJson($url, ['permissions' => [ServerPermission::BACKUP_READ->value]])->assertOk();
    expect(closed())->toBe([$selector]);

    $this->deleteJson($url)->assertNoContent();
    expect(closed())->toBe([$selector, $selector]);
});

it('asks the agent, with what to close in the token', function (): void {
    Http::fake(['*' => Http::response(['closed' => 1])]);

    (new CloseConsolesJob($this->node->id, ['subject' => 'someone', 'vm_id' => 104], 1766400000.25))
        ->handle(app(AnchorConsoleClient::class));

    Http::assertSent(function (Request $request) {
        $claims = consoleTokenClaims(Str::after($request->header('Authorization')[0], 'Bearer '));

        return $request->method() === 'POST'
            && $request->url() === 'https://anchor.example.com/api/v1/console/close'
            && $claims['console_close'] === ['subject' => 'someone', 'vm_id' => 104, 'before' => 1766400000.25];
    });
});

it('leaves an agent that cannot close consoles alone', function (): void {
    enrolledForConsoles($this->node, []);
    Http::fake();

    app(ServerOwnershipService::class)->transfer($this->server, User::factory()->create());
    (new CloseConsolesJob($this->node->id, ['vm_id' => 104], 1.0))->handle(app(AnchorConsoleClient::class));

    expect(closed())->toBe([]);
    Http::assertNothingSent();
});
