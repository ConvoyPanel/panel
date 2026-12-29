<?php

use App\Data\Server\OveragePenaltyData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\ServerBandwidth;
use App\Services\Servers\ServerBandwidthNotifier;
use App\Services\Servers\ServerBuildUpdateService;
use App\Settings\BandwidthSettings;
use App\Settings\MailSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

const BANDWIDTH_GIB = 1024 ** 3;

beforeEach(function (): void {
    Notification::fake();
    Queue::fake([SyncServerRateLimitJob::class]);

    $mail = app(MailSettings::class);
    $mail->host = 'smtp.example.com';
    $mail->save();

    [$this->owner, , $this->server] = createServerModel();
    $this->server->update([
        'lifecycle' => ServerLifecycle::READY,
        'bandwidth_limit' => 100 * BANDWIDTH_GIB,
        'bandwidth_usage' => 0,
        'bandwidth_reset_day' => 23,
    ]);

    $this->use = function (int $gib): void {
        $this->server->update(['bandwidth_usage' => $gib * BANDWIDTH_GIB]);
        app(ServerBandwidthNotifier::class)->check($this->server);
    };
    $this->events = fn () => AuditLog::query()
        ->where('event', 'like', 'server.bandwidth.%')
        ->orderBy('id')
        ->get();
});

it('records 80% and the limit once each, with what happens there', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00'));

    ($this->use)(79);
    expect(($this->events)())->toBeEmpty();

    ($this->use)(80);
    ($this->use)(85);
    ($this->use)(100);
    ($this->use)(130);

    $events = ($this->events)();

    expect($events->pluck('event')->all())->toBe([
        AuditEvent::SERVER_BANDWIDTH_NEAR_LIMIT,
        AuditEvent::SERVER_BANDWIDTH_LIMIT_REACHED,
    ])
        ->and($events->last()->subject->is($this->server))->toBeTrue()
        ->and($events->last()->actor)->toBeNull()
        ->and($events->last()->properties)->toMatchArray([
            'bandwidth_usage' => 100 * BANDWIDTH_GIB,
            'bandwidth_limit' => 100 * BANDWIDTH_GIB,
            'action' => 'throttle',
            'rate' => 1_000_000,
            'resets_at' => '2027-01-23T00:00:00+00:00',
        ]);

    Notification::assertSentToTimes($this->owner, ServerBandwidth::class, 2);
});

it('says only that all of it is used when a sync jumps past both', function (): void {
    ($this->use)(120);

    expect(($this->events)()->pluck('event')->all())->toBe([AuditEvent::SERVER_BANDWIDTH_LIMIT_REACHED]);
    Notification::assertSentToTimes($this->owner, ServerBandwidth::class, 1);
});

it('slows the server down at once, and back up after the limit is raised', function (): void {
    ($this->use)(80);
    Queue::assertNotPushed(SyncServerRateLimitJob::class);

    ($this->use)(100);
    Queue::assertPushed(SyncServerRateLimitJob::class, 1);

    app(ServerBuildUpdateService::class)->handle($this->server, ['bandwidth_limit' => 1000 * BANDWIDTH_GIB]);

    expect($this->server->fresh()->bandwidth_level)->toBe(0);
});

it('emails at most twice a month, however often the limit changes', function (): void {
    ($this->use)(80);
    ($this->use)(100);

    $this->server->update(['bandwidth_limit' => 200 * BANDWIDTH_GIB]);
    ($this->use)(100);
    ($this->use)(200);

    expect(($this->events)())->toHaveCount(3);
    Notification::assertSentToTimes($this->owner, ServerBandwidth::class, 2);

    // The next month starts from nothing.
    $this->travelTo(CarbonImmutable::parse('2027-01-23 00:05'));
    $this->artisan('servers:reset-usages')->assertSuccessful();
    $this->server->refresh();

    expect($this->server->bandwidth_level)->toBe(0);
    Queue::assertPushed(SyncServerRateLimitJob::class, fn ($job) => $job->queue === 'sync');

    ($this->use)(160);
    Notification::assertSentToTimes($this->owner, ServerBandwidth::class, 3);
});

it('sends no email when that is off, without a mail server or to the owner of a suspended server', function (Closure $given): void {
    $given($this->server);

    ($this->use)(100);

    Notification::assertNothingSent();
    expect(($this->events)())->toHaveCount(1);
})->with([
    'setting off' => function (): void {
        $settings = app(BandwidthSettings::class);
        $settings->send_usage_emails = false;
        $settings->save();
    },
    'no mail server' => function (): void {
        $mail = app(MailSettings::class);
        $mail->host = '';
        $mail->save();
    },
    'suspended' => fn ($server) => $server->update(['suspended_at' => now()]),
]);

it('says nothing about a server with unlimited or no bandwidth', function (int $limit): void {
    $this->server->update(['bandwidth_limit' => $limit]);

    ($this->use)(5000);

    expect(($this->events)())->toBeEmpty();
})->with([-1, 0]);

it('says in the email how fast it runs and until when', function (int $level, OveragePenaltyData $penalty, string $expected): void {
    $this->server->update(['name' => 'web-01']);

    $mail = (new ServerBandwidth(
        $this->server,
        $level,
        (int) (1.6 * 1024 * BANDWIDTH_GIB),
        2048 * BANDWIDTH_GIB,
        $penalty,
        CarbonImmutable::parse('2027-01-23'),
    ))->toMail($this->owner);

    $html = str_replace(["\u{2068}", "\u{2069}"], '', html_entity_decode($mail->render(), ENT_QUOTES));

    expect($html)->toContain($expected)
        ->toContain('1.6 TiB of 2 TiB')
        ->toContain('January 23, 2027')
        ->and($mail->subject)->toBe($level === 100 ? 'web-01 used all of its bandwidth' : 'web-01 used 80% of its bandwidth');
})->with([
    'near, slowed' => [80, OveragePenaltyData::throttle(1_000_000), 'web-01 has used 1.6 TiB of its 2 TiB. When it reaches 2 TiB, it slows down to 1 MB/s until January 23.'],
    'near, disconnected' => [80, OveragePenaltyData::disconnect(), 'When it reaches 2 TiB, it is disconnected from the network until January 23.'],
    'reached, slowed' => [100, OveragePenaltyData::throttle(12_500_000), 'web-01 has used its 2 TiB and now runs at 12.5 MB/s. On January 23 it returns to full speed.'],
    'reached, disconnected' => [100, OveragePenaltyData::disconnect(), 'web-01 has used its 2 TiB and is disconnected from the network until January 23.'],
]);

it('knows when the count starts over', function (string $today, int $day, string $startedAt, string $expected): void {
    $this->travelTo(CarbonImmutable::parse($today));
    $this->server->update(['bandwidth_reset_day' => $day, 'bandwidth_period_started_at' => $startedAt]);

    expect($this->server->bandwidthResetsAt()->toDateString())->toBe($expected);
})->with([
    'later this month' => ['2026-12-10 10:00', 23, '2026-11-23 00:05', '2026-12-23'],
    'today, already done' => ['2026-12-23 10:00', 23, '2026-12-23 00:05', '2027-01-23'],
    'a day this month lacks' => ['2027-02-10', 31, '2027-01-31 00:05', '2027-02-28'],
    'on the last day, already done' => ['2027-02-28 12:00', 31, '2027-02-28 00:05', '2027-03-31'],
    'over the end of the year' => ['2026-12-31', 5, '2026-12-05 00:05', '2027-01-05'],
    'missed while the panel was down' => ['2026-12-24 10:00', 23, '2026-11-23 00:05', '2026-12-25'],
]);

it('sends customers what really happens at the limit', function (): void {
    $this->server->node->update(['overage_penalty' => ['action' => 'disconnect', 'rate' => null]]);

    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.overage_penalty', null)
        ->assertJsonPath('data.effective_overage_penalty.action', 'disconnect');
});

it('lets an admin switch the emails off', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $penalty = ['overage_penalty' => ['action' => 'throttle', 'rate' => 2_000_000]];

    $this->actingAs($admin)
        ->putJson('/api/admin/settings/bandwidth', [...$penalty, 'send_usage_emails' => false])
        ->assertOk()
        ->assertJsonPath('data.send_usage_emails', false);

    // Left out, it stays.
    $this->actingAs($admin)->putJson('/api/admin/settings/bandwidth', $penalty)
        ->assertOk()
        ->assertJsonPath('data.send_usage_emails', false);
});
