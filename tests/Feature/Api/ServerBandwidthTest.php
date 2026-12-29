<?php

use App\Models\BandwidthPeriod;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Carbon;

/*
 * What servers used, this month and before, for billing.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-20 12:00:00');

    [$this->user, $this->node, $this->server] = createServerModel();
    $this->server->forceFill([
        'external_id' => 'service-7',
        'bandwidth_reset_day' => 15,
        'bandwidth_period_started_at' => '2026-06-15 00:05:00',
        'bandwidth_usage' => 300,
        'bandwidth_limit' => 1000,
    ])->save();

    foreach (['2026-04-15' => 100, '2026-05-15' => 200] as $start => $usage) {
        $this->server->bandwidthPeriods()->create([
            'started_at' => $start,
            'ended_at' => Carbon::parse($start)->addMonth(),
            'usage' => $usage,
            'limit' => 1000,
        ]);
    }

    $this->current = ['usage' => 300, 'limit' => 1000, 'from' => '2026-06-15T00:05:00+00:00', 'to' => '2026-07-15T00:00:00+00:00'];
    $this->previous = ['usage' => 200, 'limit' => 1000, 'from' => '2026-05-15T00:00:00+00:00', 'to' => '2026-06-15T00:00:00+00:00'];
});

afterEach(fn () => Carbon::setTestNow());

it('lists every server with this month and the last one', function (): void {
    [, , $new] = createServerModel();
    $token = app(CreateApplicationTokenService::class)->handle(admin(), 'Billing');

    $rows = $this->withToken($token->plainTextToken)
        ->getJson('/api/application/v1/servers/bandwidth')
        ->assertOk()
        ->json('data');

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBe([
            'id' => $this->server->id,
            'uuid' => $this->server->uuid,
            'external_id' => 'service-7',
            'name' => $this->server->name,
            'user_id' => $this->user->id,
            'current' => $this->current,
            'previous' => $this->previous,
        ])
        ->and($rows[1])->id->toBe($new->id)->previous->toBeNull();

    $this->withToken($token->plainTextToken)
        ->getJson('/api/application/v1/servers/bandwidth?filter[external_id]=service-7')
        ->assertJsonPath('pagination.total', 1);
});

it('has the months before, for the admin and for the customer', function (): void {
    $expected = [
        'current' => $this->current,
        'past' => [$this->previous, ['usage' => 100, 'limit' => 1000, 'from' => '2026-04-15T00:00:00+00:00', 'to' => '2026-05-15T00:00:00+00:00']],
    ];

    $this->actingAs(admin())->getJson("/api/admin/servers/{$this->server->uuid}/bandwidth")->assertOk()->assertExactJson(['data' => $expected]);
    $this->actingAs($this->user)->getJson("/api/client/v1/servers/{$this->server->uuid}/bandwidth")->assertOk()->assertExactJson(['data' => $expected]);
    $this->actingAs(User::factory()->create())->getJson("/api/client/v1/servers/{$this->server->uuid}/bandwidth")->assertNotFound();
});

it('keeps a month for two years', function (): void {
    $old = $this->server->bandwidthPeriods()->create(['started_at' => '2024-05-15', 'ended_at' => '2024-06-15', 'usage' => 1, 'limit' => 1000]);

    $this->artisan('model:prune', ['--model' => [BandwidthPeriod::class]])->assertSuccessful();

    expect(BandwidthPeriod::query()->count())->toBe(2)
        ->and($old->fresh())->toBeNull();
});
