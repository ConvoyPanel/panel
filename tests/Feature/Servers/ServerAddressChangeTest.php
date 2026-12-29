<?php

use App\Data\Server\Migration\AddressChangeData;
use App\Data\Server\Migration\PortChangeData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressVersion;
use App\Enums\Network\PortForwardProtocol;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\ServerAddressesChanged;
use App\Services\Servers\ServerAddressChangeService;
use App\Settings\MailSettings;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $mail = app(MailSettings::class);
    $mail->host = 'smtp.example.com';
    $mail->save();

    [$this->owner, , $this->server] = createServerModel();
    $this->server->update(['name' => 'web-01']);
    $this->changes = app(ServerAddressChangeService::class);
});

function addressChange(string $from, string $to): AddressChangeData
{
    return new AddressChangeData(str_contains($from, ':') ? AddressVersion::IPv6 : AddressVersion::IPv4, $from, $to);
}

it('emails the owner, shows it on the server\'s page and records an event', function (): void {
    $this->travelTo('2026-12-23 12:00');

    $this->changes->record($this->server, [
        addressChange('203.0.113.24', '198.51.100.24'),
        addressChange('2001:db8:10::2', '2001:db8:20::2'),
    ], []);

    Notification::assertSentTo($this->owner, ServerAddressesChanged::class, function (ServerAddressesChanged $mail) {
        $message = $mail->toMail($this->owner);

        expect($message->subject)->toBe('web-01 has new addresses')
            ->and((string) $message->render())
            ->toContain("\u{2068}web-01\u{2069} was moved on December 23 and its addresses changed.")
            ->toContain('198.51.100.24')
            ->toContain('was 203.0.113.24')
            ->toContain('was 2001:db8:10::2')
            ->toContain("\u{2068}web-01\u{2069} is in your Convoy account");

        return true;
    });

    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.address_change.changed_at', fn (string $at) => str_starts_with($at, '2026-12-23T12:00:00'))
        ->assertJsonPath('data.address_change.addresses.0.from', '203.0.113.24')
        ->assertJsonPath('data.address_change.addresses.0.to', '198.51.100.24');

    $event = AuditLog::firstWhere('event', AuditEvent::SERVER_ADDRESSES_CHANGED);
    expect($event->properties['addresses'][0])->toBe(['version' => 'ipv4', 'from' => '203.0.113.24', 'to' => '198.51.100.24']);
});

it('says so when only ports changed, and which stopped working', function (): void {
    $this->changes->record($this->server, [], [
        new PortChangeData(PortForwardProtocol::TCP, 22, '203.0.113.5:20001', '198.51.100.7:20004'),
        new PortChangeData(PortForwardProtocol::TCP, 80, '203.0.113.5:20002', null),
    ]);

    Notification::assertSentTo($this->owner, ServerAddressesChanged::class, function (ServerAddressesChanged $mail) {
        $message = $mail->toMail($this->owner);

        expect($message->subject)->toBe('web-01 has new ports')
            ->and((string) $message->render())
            ->toContain('Forward to port 22')
            ->toContain('198.51.100.7:20004')
            ->toContain('was 203.0.113.5:20001')
            ->toContain('Stopped working');

        return true;
    });
});

it('sends nothing when the move changed nothing, or when mail isn\'t set up', function (): void {
    $this->changes->record($this->server, [], []);

    expect($this->server->fresh()->address_change)->toBeNull();

    $mail = app(MailSettings::class);
    $mail->host = '';
    $mail->save();
    $this->changes->record($this->server, [addressChange('203.0.113.24', '198.51.100.24')], []);

    Notification::assertNothingSent();
    expect($this->server->fresh()->address_change)->not->toBeNull();
});

it('shows what changed since the notice was last dismissed', function (): void {
    $this->changes->record($this->server, [
        addressChange('203.0.113.24', '198.51.100.24'),
        addressChange('203.0.113.25', '198.51.100.25'),
    ], []);
    // One goes on to a third address and the other back to its first.
    $this->changes->record($this->server->fresh(), [
        addressChange('198.51.100.24', '192.0.2.24'),
        addressChange('198.51.100.25', '203.0.113.25'),
    ], []);

    expect($this->server->fresh()->address_change->addresses)->toHaveCount(1)
        ->and($this->server->fresh()->address_change->addresses[0]->from)->toBe('203.0.113.24')
        ->and($this->server->fresh()->address_change->addresses[0]->to)->toBe('192.0.2.24');

    // Back where it was: there is nothing left to say.
    $this->changes->record($this->server->fresh(), [addressChange('192.0.2.24', '203.0.113.24')], []);

    expect($this->server->fresh()->address_change)->toBeNull();
});

it('lets the owner dismiss the notice, and nobody they shared the server with', function (): void {
    $this->changes->record($this->server, [addressChange('203.0.113.24', '198.51.100.24')], []);

    $subuser = User::factory()->create();
    $this->server->subusers()->create(['user_id' => $subuser->id, 'permissions' => ['settings.network']]);

    $this->actingAs($subuser)
        ->deleteJson("/api/client/v1/servers/{$this->server->uuid}/address-change")
        ->assertForbidden();

    $this->actingAs($this->owner)
        ->deleteJson("/api/client/v1/servers/{$this->server->uuid}/address-change")
        ->assertNoContent();

    expect($this->server->fresh()->address_change)->toBeNull();
});
