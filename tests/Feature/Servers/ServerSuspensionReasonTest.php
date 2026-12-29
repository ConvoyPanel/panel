<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\ServerPermission;
use App\Models\AuditLog;
use App\Notifications\ServerSuspended;
use App\Settings\MailSettings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
    fakeProxmox();

    $mail = app(MailSettings::class);
    $mail->host = 'smtp.example.com';
    $mail->save();

    [$this->owner, , $this->server] = createServerModel();
    $this->server->update(['lifecycle' => ServerLifecycle::READY]);
    $this->admin = admin();
    $this->suspend = fn (array $payload = []) => $this->actingAs($this->admin)
        ->postJson("/api/admin/servers/{$this->server->id}/settings/suspend", $payload);
});

it('keeps who suspended a server and why, until it is unsuspended', function (): void {
    $this->admin->update(['name' => 'Anna Smith']);

    ($this->suspend)(['reason' => 'Invoice 1042 is unpaid.'])->assertNoContent();

    $this->getJson("/api/admin/servers/{$this->server->id}")
        ->assertOk()
        ->assertJsonPath('data.suspension_reason', 'Invoice 1042 is unpaid.')
        ->assertJsonPath('data.suspended_by', 'Anna Smith');

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_SUSPENDED)->sole()->properties->get('reason'))
        ->toBe('Invoice 1042 is unpaid.');

    $this->postJson("/api/admin/servers/{$this->server->id}/settings/unsuspend")->assertNoContent();

    expect($this->server->fresh())
        ->suspension_reason->toBeNull()
        ->suspended_by->toBeNull();
    $this->getJson("/api/admin/servers/{$this->server->id}")->assertJsonMissingPath('data.suspended_by');
});

it('tells the owner why, and nobody the server is shared with', function (): void {
    $guest = subuser($this->server, ServerPermission::cases());
    ($this->suspend)(['reason' => 'Invoice 1042 is unpaid.']);

    $url = "/api/client/v1/servers/{$this->server->uuid}";
    $this->actingAs($this->owner)->getJson($url)
        ->assertJsonPath('data.suspension_reason', 'Invoice 1042 is unpaid.')
        ->assertJsonMissingPath('data.suspended_by');
    $this->actingAs($guest)->getJson($url)->assertJsonPath('data.suspension_reason', null);

    // Nor in its activity, once it is back.
    $this->server->update(['suspended_at' => null]);
    $reasonFor = fn ($user) => collect($this->actingAs($user)->getJson("{$url}/audit-logs")->assertOk()->json('data'))
        ->firstWhere('event', 'admin.server.suspended')['properties'];

    expect($reasonFor($this->owner))->toBe(['reason' => 'Invoice 1042 is unpaid.'])
        ->and($reasonFor($guest))->toBe([]);
});

it('emails the owner only when asked to, and once', function (): void {
    ($this->suspend)(['reason' => 'Invoice 1042 is unpaid.']);
    Notification::assertNothingSent();

    $this->server->fresh()->update(['suspended_at' => null]);
    ($this->suspend)(['send_email' => true]);
    ($this->suspend)(['send_email' => true, 'reason' => 'Now with a reason']);

    Notification::assertSentToTimes($this->owner, ServerSuspended::class, 1);
    expect($this->server->fresh()->suspension_reason)->toBe('Now with a reason');
});

it('sends no email without a mail server', function (): void {
    $mail = app(MailSettings::class);
    $mail->host = '';
    $mail->save();

    ($this->suspend)(['send_email' => true])->assertNoContent();

    Notification::assertNothingSent();
});

it('says in the email what it is about', function (): void {
    $this->server->update(['name' => 'web-01']);

    $mail = (new ServerSuspended($this->server, 'Invoice <1042> is unpaid.'))->toMail($this->owner);

    expect($mail->subject)->toBe('web-01 is suspended')
        ->and($mail->render())
        ->toContain('Invoice &lt;1042&gt; is unpaid.')
        ->toContain('/servers/'.$this->server->uuid_short)
        ->and((new ServerSuspended($this->server, null))->toMail($this->owner)->render())
        ->not->toContain('Reason');
});

it('puts nothing down when the node refuses', function (): void {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['errors' => ['boom']], 500)]);

    ($this->suspend)(['reason' => 'Unpaid', 'send_email' => true]);

    expect($this->server->fresh())
        ->suspended_at->toBeNull()
        ->suspension_reason->toBeNull()
        ->suspended_by->toBeNull();
    Notification::assertNothingSent();
});
