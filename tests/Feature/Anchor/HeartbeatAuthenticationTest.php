<?php

use App\Enums\Node\NodeStatus;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Node;
use App\Services\Api\JWTService;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;

/*
 * An Anchor signs each heartbeat with its installation secret instead of
 * sending the secret. Older ones still send `<uuid>.<secret>`.
 */

function heartbeatBody(Node $node): string
{
    return json_encode([
        'version' => '0.1.0',
        'mode' => 'agent',
        'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
        'capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY],
    ]);
}

/** @param  array<string, mixed>  $overrides */
function heartbeatToken(Node $node, string $body, array $overrides = []): string
{
    $secret = $overrides['secret'] ?? (string) $node->anchorSecret();
    $config = Configuration::forSymmetricSigner(new Sha256, InMemory::plainText($secret));
    $now = CarbonImmutable::now();

    return $config->builder()
        ->issuedBy((string) $node->anchorUuid())
        ->relatedTo($overrides['sub'] ?? (string) $node->anchorUuid())
        ->permittedFor($overrides['aud'] ?? AnchorProtocol::HEARTBEAT_AUDIENCE)
        ->identifiedBy(bin2hex(random_bytes(16)))
        ->issuedAt($overrides['iat'] ?? $now)
        ->canOnlyBeUsedAfter($overrides['iat'] ?? $now)
        ->expiresAt($overrides['exp'] ?? $now->addMinutes(2))
        ->withClaim('sha256', $overrides['sha256'] ?? hash('sha256', $body))
        ->getToken($config->signer(), $config->signingKey())
        ->toString();
}

function sendHeartbeat(string $bearer, string $body): TestResponse
{
    return test()->call('POST', '/api/anchor/heartbeat', [], [], [], [
        'HTTP_AUTHORIZATION' => "Bearer {$bearer}",
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $body);
}

it('accepts a heartbeat signed with the installation secret', function (): void {
    $node = Node::factory()->withAgent()->create();
    $body = heartbeatBody($node);

    sendHeartbeat(heartbeatToken($node, $body), $body)->assertOk();

    expect($node->fresh()->agent_version)->toBe('0.1.0');
});

/*
 * Byte for byte what Anchor's `heartbeat_token` produces: jsonwebtoken's
 * default header, integer timestamps, claims in this order.
 */
it('accepts a token shaped the way Anchor signs it', function (): void {
    $node = Node::factory()->withAgent()->create();
    $body = heartbeatBody($node);
    $now = time();
    $encode = fn (string $json) => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    $header = $encode('{"typ":"JWT","alg":"HS256"}');
    $claims = $encode(json_encode([
        'iss' => $node->anchorUuid(),
        'sub' => $node->anchorUuid(),
        'aud' => AnchorProtocol::HEARTBEAT_AUDIENCE,
        'iat' => $now,
        'nbf' => $now,
        'exp' => $now + 120,
        'jti' => bin2hex(random_bytes(16)),
        'sha256' => hash('sha256', $body),
    ]));
    $signature = $encode(hash_hmac('sha256', "{$header}.{$claims}", (string) $node->anchorSecret(), true));

    sendHeartbeat("{$header}.{$claims}.{$signature}", $body)->assertOk();
});

it('accepts each token once', function (): void {
    $node = Node::factory()->withAgent()->create();
    $body = heartbeatBody($node);
    $token = heartbeatToken($node, $body);

    sendHeartbeat($token, $body)->assertOk();

    sendHeartbeat($token, $body)
        ->assertUnauthorized()
        ->assertJsonPath('message', 'This heartbeat token was already used.');
});

it('refuses a token with no id', function (): void {
    $node = Node::factory()->withAgent()->create();
    $body = heartbeatBody($node);
    $config = Configuration::forSymmetricSigner(new Sha256, InMemory::plainText((string) $node->anchorSecret()));
    $now = CarbonImmutable::now();
    $token = $config->builder()
        ->relatedTo((string) $node->anchorUuid())
        ->permittedFor(AnchorProtocol::HEARTBEAT_AUDIENCE)
        ->issuedAt($now)
        ->canOnlyBeUsedAfter($now)
        ->expiresAt($now->addMinutes(2))
        ->withClaim('sha256', hash('sha256', $body))
        ->getToken($config->signer(), $config->signingKey())
        ->toString();

    sendHeartbeat($token, $body)->assertUnauthorized();
});

it('still accepts the uuid and secret from an older Anchor', function (): void {
    $node = Node::factory()->withAgent()->create();
    $body = heartbeatBody($node);

    sendHeartbeat($node->anchorUuid().'.'.$node->anchorSecret(), $body)->assertOk();
});

it('refuses a token that does not verify', function (Closure $overrides): void {
    $node = Node::factory()->withAgent()->create();
    $body = heartbeatBody($node);

    sendHeartbeat(heartbeatToken($node, $body, $overrides($node)), $body)->assertUnauthorized();
})->with([
    'signed with another secret' => [fn () => ['secret' => str_repeat('x', 40)]],
    'for another audience' => [fn () => ['aud' => 'something-else']],
    'for another body' => [fn () => ['sha256' => hash('sha256', 'another body')]],
    'expired' => [fn () => [
        'iat' => CarbonImmutable::now()->subMinutes(10),
        'exp' => CarbonImmutable::now()->subMinutes(5),
    ]],
    'naming no installation' => [fn () => ['sub' => 'no-such-installation']],
]);

it('refuses a bearer whose id is not a uuid', function (): void {
    $node = Node::factory()->withAgent()->create();

    sendHeartbeat('not-a-uuid.'.$node->anchorSecret(), heartbeatBody($node))->assertUnauthorized();
});

it('refuses another installation\'s token', function (): void {
    $node = Node::factory()->withAgent()->create();
    $other = Node::factory()->withAgent()->create();
    $body = heartbeatBody($node);

    // Signed with the other node's secret but naming this one.
    sendHeartbeat(
        heartbeatToken($node, $body, ['secret' => (string) $other->anchorSecret()]),
        $body,
    )->assertUnauthorized();
});

it('refuses a console token minted for the agent', function (): void {
    $node = Node::factory()->withAgent()->create();
    $body = heartbeatBody($node);
    $token = app(JWTService::class)->issue(
        signingKey: (string) $node->anchorSecret(),
        audience: (string) $node->anchorUuid(),
        identifier: 'x',
        claims: ['sha256' => hash('sha256', $body)],
        expiresAt: CarbonImmutable::now()->addMinute(),
        subject: (string) $node->anchorUuid(),
    )->toString();

    sendHeartbeat($token, $body)->assertUnauthorized();
});

it('checks a node that was unreachable, or never checked, as soon as its Anchor reports in', function (array $state, bool $polls): void {
    $node = Node::factory()->withAgent()->create();
    $node->forceFill($state)->save();
    $body = heartbeatBody($node);

    sendHeartbeat(heartbeatToken($node, $body), $body)->assertOk();

    $polls ? Queue::assertPushed(PollNodeStatusJob::class, 1) : Queue::assertNotPushed(PollNodeStatusJob::class);
})->with([
    'unreachable' => [fn () => ['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now()], true],
    'never checked' => [['status_checked_at' => null], true],
    'online' => [fn () => ['status' => NodeStatus::ONLINE, 'status_checked_at' => now()], false],
]);
