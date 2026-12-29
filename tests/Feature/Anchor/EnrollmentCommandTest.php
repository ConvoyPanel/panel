<?php

use App\Enums\Anchor\AnchorMode;
use App\Enums\Audit\AuditEvent;
use App\Models\AnchorEnrollmentKey;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\PanelIdentity;
use Illuminate\Support\Facades\Artisan;

/*
 * `convoy enrollment-command`: the enrollment commands the panel issues,
 * printed on the panel's host so the key they pin never has to come through a
 * browser.
 */

function enrollmentCommandOutput(string $arguments): array
{
    $status = Artisan::call("anchor:enrollment-command {$arguments}");

    return [$status, Artisan::output()];
}

it('prints a node\'s enrollment command, as the panel issues it', function (): void {
    $node = Node::factory()->withAgent()->create(['display_name' => 'pve-07']);

    [$status, $output] = enrollmentCommandOutput('pve-07');

    expect($status)->toBe(0)
        ->and($output)->toContain('anchor enroll --panel-url '.$node->anchorPanelUrl()." --token 'anc_enroll_")
        ->and($output)->toContain('--panel-key '.app(PanelIdentity::class)->fingerprint());

    preg_match("/--token '([^']+)'/", $output, $token);
    expect($node->refresh()->agent_enrollment_token_hash)->toBe(hash('sha256', $token[1]))
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_ANCHOR_ENROLLMENT_ROTATED)->sole()->subject_id)
        ->toBe($node->id);
});

it('finds a node by id or by its Proxmox name', function (): void {
    $node = Node::factory()->withAgent()->create(['display_name' => 'Frankfurt 1', 'name' => 'pve-fra-1']);

    expect(enrollmentCommandOutput((string) $node->id)[0])->toBe(0)
        ->and(enrollmentCommandOutput('pve-fra-1')[0])->toBe(0);
});

it('refuses a name that matches no node or more than one', function (): void {
    Node::factory()->withAgent()->count(2)->create(['display_name' => 'pve']);

    [$status, $output] = enrollmentCommandOutput('pve');
    expect($status)->toBe(1)->and($output)->toContain('More than one node is named pve');

    [$status, $output] = enrollmentCommandOutput('nowhere');
    expect($status)->toBe(1)->and($output)->toContain("There's no node named nowhere");
});

it('prints a relay\'s with --relay', function (): void {
    $relay = Relay::factory()->enrolled()->create(['name' => 'Edge relay']);

    [$status, $output] = enrollmentCommandOutput('--relay="Edge relay"');

    expect($status)->toBe(0)
        ->and($output)->toContain('--panel-key '.app(PanelIdentity::class)->fingerprint())
        ->and($relay->refresh()->enrollment_token_hash)->not->toBeNull();
});

it('leaves the bundled relay to enroll itself', function (): void {
    Relay::factory()->enrolled()->create(['name' => 'Bundled relay', 'bundled' => true]);

    expect(enrollmentCommandOutput('--relay="Bundled relay"')[0])->toBe(1);
});

it('prints a single-use command for a new node with --new', function (): void {
    [$status, $output] = enrollmentCommandOutput('--new="Rack 4"');

    $key = AnchorEnrollmentKey::sole();
    expect($status)->toBe(0)
        ->and($output)->toContain("--token 'anc_key_")
        ->and($output)->toContain('--panel-key '.app(PanelIdentity::class)->fingerprint())
        ->and($key->name)->toBe('Rack 4')
        ->and($key->mode)->toBe(AnchorMode::AGENT)
        ->and($key->max_uses)->toBe(1)
        ->and((int) round(now()->diffInMinutes($key->expires_at)))->toBe(15)
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_ANCHOR_ENROLLMENT_KEY_CREATED)->exists())->toBeTrue();
});

it('needs exactly one of a node, --relay and --new', function (string $arguments): void {
    expect(enrollmentCommandOutput($arguments)[0])->toBe(1);
})->with([
    'none' => [''],
    'two' => ['pve-07 --new=x'],
]);
