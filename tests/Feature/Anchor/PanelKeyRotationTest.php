<?php

use App\Enums\Anchor\PanelKeyStatus;
use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\Node;
use App\Services\Anchor\PanelIdentity;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\PanelKey;

/*
 * Rotating the panel's key: `convoy panel-key rotate`, then `retire`, and
 * `replace` for a key that may have leaked.
 */

function rotationVectors(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/Anchor/identity-vectors.json')), true);
}

/** The panel holding the vectors' old key, rotating to their new one since their timestamp. */
function rotatingPanel(): array
{
    $vectors = rotationVectors();
    $directory = panelKeys($vectors['keys']['old']['seed_hex'], $vectors['keys']['new']['seed_hex']);
    touch("{$directory}/identity.next.key", $vectors['rotation']['object']['issued_at']);

    return [
        new PanelKey(hex2bin($vectors['keys']['old']['seed_hex'])),
        new PanelKey(hex2bin($vectors['keys']['new']['seed_hex'])),
        $directory,
    ];
}

function nodeOnKey(?PanelKey $key): Node
{
    return Node::factory()->withAgent()->create([
        'agent_enrolled_at' => now(),
        'agent_panel_key' => $key?->keyId(),
    ]);
}

it('signs the rotation statement the way the vectors do', function (): void {
    [$old, $new] = rotatingPanel();
    $vector = rotationVectors()['rotation'];

    expect(PanelIdentity::rotationStatement($old, $new, $vector['object']['issued_at']))->toBe($vector['statement'])
        ->and(app(PanelIdentity::class)->rotationFor($old))->toBe($vector['object']);
});

it('hands the statement to an installation on the old key, signed with that key', function (): void {
    [$old] = rotatingPanel();
    $nonce = bin2hex(random_bytes(16));

    $response = $this->getJson('/api/anchor/identity', [
        AnchorProtocol::NONCE_HEADER => $nonce,
        AnchorProtocol::PANEL_KEY_HEADER => $old->keyId(),
    ]);

    assertSignedBy($response, $old, $nonce);
    expect($response->json('key.id'))->toBe($old->keyId())
        ->and($response->json('rotation'))->toBe(rotationVectors()['rotation']['object']);
});

it('answers an installation on the new key with the new key and no statement', function (): void {
    [, $new] = rotatingPanel();

    $response = $this->getJson('/api/anchor/identity', [AnchorProtocol::PANEL_KEY_HEADER => $new->keyId()]);

    assertSignedBy($response, $new);
    expect($response->json('key.id'))->toBe($new->keyId())
        ->and($response->json('rotation'))->toBeNull();
});

it('answers an installation that names no key with the new one', function (): void {
    [, $new] = rotatingPanel();

    assertSignedBy($this->getJson('/api/anchor/identity'), $new);
});

it('starts a rotation', function (): void {
    $directory = panelKeys();
    $old = app(PanelIdentity::class)->current();

    $this->artisan('anchor:panel-key rotate')->assertSuccessful();

    app()->forgetScopedInstances();
    $identity = app(PanelIdentity::class);
    $new = $identity->primary();

    expect($identity->current()->fingerprint())->toBe($old->fingerprint())
        ->and($new->fingerprint())->not->toBe($old->fingerprint())
        ->and(fileperms("{$directory}/identity.next.key") & 0777)->toBe(0600)
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_ANCHOR_PANEL_KEY_ROTATED)->sole()->properties['fingerprint'])
        ->toBe($new->fingerprint());

    // New enrollment commands carry the new key.
    $command = $this->actingAs(admin())
        ->postJson('/api/admin/anchors/enrollment-keys', ['name' => 'Rack 4'])
        ->json('data.command');
    expect($command)->toEndWith("--panel-key {$new->fingerprint()}");

    $this->artisan('anchor:panel-key rotate')->assertFailed();
});

it('tells which installations are on which key', function (): void {
    [$old, $new] = rotatingPanel();
    $moved = nodeOnKey($new);
    $waiting = nodeOnKey($old);
    $unpinned = nodeOnKey(null);
    $retired = Node::factory()->withAgent()->create(['agent_enrolled_at' => now(), 'agent_panel_key' => '0123456789abcdef']);

    expect($moved->anchorPanelKeyStatus())->toBe(PanelKeyStatus::PINNED)
        ->and($waiting->anchorPanelKeyStatus())->toBe(PanelKeyStatus::PREVIOUS)
        ->and($unpinned->anchorPanelKeyStatus())->toBe(PanelKeyStatus::NONE)
        ->and($retired->anchorPanelKeyStatus())->toBe(PanelKeyStatus::RETIRED);

    $this->artisan('anchor:panel-key')
        ->expectsOutputToContain("Fingerprint  {$new->fingerprint()}")
        ->expectsOutputToContain("Old key      {$old->fingerprint()}")
        ->expectsOutputToContain("Still on the old key: {$waiting->display_name}.")
        ->expectsOutputToContain("anchor pin-panel-key {$new->fingerprint()}")
        ->assertSuccessful();
});

it('waits for every installation before it retires the old key', function (): void {
    [$old, $new, $directory] = rotatingPanel();
    $waiting = nodeOnKey($old);

    $this->artisan('anchor:panel-key retire')
        ->expectsOutputToContain($waiting->display_name)
        ->assertFailed();
    expect(file_exists("{$directory}/identity.next.key"))->toBeTrue();

    $waiting->update(['agent_panel_key' => $new->keyId()]);
    $this->artisan('anchor:panel-key retire')->assertSuccessful();

    app()->forgetScopedInstances();
    $identity = app(PanelIdentity::class);
    expect($identity->current()->fingerprint())->toBe($new->fingerprint())
        ->and($identity->rotating())->toBeFalse()
        ->and(file_exists("{$directory}/identity.next.key"))->toBeFalse()
        ->and(PanelKey::fromFile(file_get_contents("{$directory}/identity.key"))->fingerprint())->toBe($new->fingerprint())
        ->and($waiting->refresh()->anchorPanelKeyStatus())->toBe(PanelKeyStatus::PINNED);
});

it('retires it anyway with --force, and lists who has to enroll again', function (): void {
    [$old, $new] = rotatingPanel();
    $waiting = nodeOnKey($old);

    $this->artisan('anchor:panel-key retire --force')
        ->expectsOutputToContain("These no longer accept the panel's replies: {$waiting->display_name}.")
        ->assertSuccessful();

    app()->forgetScopedInstances();
    expect(app(PanelIdentity::class)->fingerprint())->toBe($new->fingerprint())
        ->and($waiting->refresh()->anchorPanelKeyStatus())->toBe(PanelKeyStatus::RETIRED);
});

it('has no rotation to retire when none started', function (): void {
    panelKeys();

    $this->artisan('anchor:panel-key retire')->assertFailed();
});

it('replaces the key only when told nothing is cut off, or with --force', function (): void {
    $directory = panelKeys(rotationVectors()['keys']['old']['seed_hex']);
    $old = app(PanelIdentity::class)->current();
    $pinned = nodeOnKey($old);

    $this->artisan('anchor:panel-key replace')->expectsOutputToContain($pinned->display_name)->assertFailed();
    app()->forgetScopedInstances();
    expect(app(PanelIdentity::class)->fingerprint())->toBe($old->fingerprint());

    $this->artisan('anchor:panel-key replace --force')->assertSuccessful();

    app()->forgetScopedInstances();
    $identity = app(PanelIdentity::class);
    expect($identity->fingerprint())->not->toBe($old->fingerprint())
        ->and($identity->rotating())->toBeFalse()
        ->and(fileperms("{$directory}/identity.key") & 0777)->toBe(0600)
        ->and($pinned->refresh()->anchorPanelKeyStatus())->toBe(PanelKeyStatus::RETIRED)
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_ANCHOR_PANEL_KEY_REPLACED)->sole()->properties['fingerprint'])
        ->toBe($identity->fingerprint());
});

it('replaces a key nobody has pinned without asking', function (): void {
    panelKeys();
    $old = app(PanelIdentity::class)->fingerprint();
    nodeOnKey(null);

    $this->artisan('anchor:panel-key replace')->assertSuccessful();

    app()->forgetScopedInstances();
    expect(app(PanelIdentity::class)->fingerprint())->not->toBe($old);
});

it('prints the fingerprint alone for scripts', function (): void {
    panelKeys();

    $this->artisan('anchor:panel-key --fingerprint')
        ->expectsOutput(app(PanelIdentity::class)->fingerprint())
        ->assertSuccessful();
});
