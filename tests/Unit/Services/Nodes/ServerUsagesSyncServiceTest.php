<?php

use App\Services\Nodes\ServerUsagesSyncService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('can sync server usages', function (): void {
    Http::fake([
        '*/rrddata*' => Http::response(
            file_get_contents(
                base_path(
                    'tests/Fixtures/Repositories/Server/GetServerMetricsData.hourly.average.json',
                ),
            ),
            200,
        ),
    ]);

    [$_, $node, $server] = createServerModel();

    // generate a carbon date on the first of March 2023
    $server->update([
        'hydrated_at' => Carbon::create(2023, 3, 1, 0, 0, 0, 'UTC'),
    ]);

    app(ServerUsagesSyncService::class)->handle($node);

    $server->refresh();

    expect($server->bandwidth_usage)->toBe(7563000);
});

/*
 * The sync read the usage, fetched the statistics, then wrote back what it read plus what it
 * counted. An admin's edit or the monthly reset in between was overwritten.
 */
it('adds to the usage as it stands when the sync writes, not as it was read', function (): void {
    [$_, $node, $server] = createServerModel();
    $server->update([
        'bandwidth_usage' => 50_000_000,
        'hydrated_at' => Carbon::create(2023, 3, 1, 0, 0, 0, 'UTC'),
    ]);

    // The usage is reset while the statistics are being read.
    Http::fake([
        '*/rrddata*' => function () use ($server) {
            DB::table('servers')->where('id', $server->id)->update(['bandwidth_usage' => 0]);

            return Http::response(file_get_contents(
                base_path('tests/Fixtures/Repositories/Server/GetServerMetricsData.hourly.average.json'),
            ), 200);
        },
    ]);

    app(ServerUsagesSyncService::class)->handle($node);

    expect($server->refresh()->bandwidth_usage)->toBe(7563000);
});

function usageRow(int $time): array
{
    return ['time' => $time, 'cpu' => 0, 'mem' => 0, 'maxmem' => 1, 'netin' => 100, 'netout' => 0, 'diskread' => 0, 'diskwrite' => 0];
}

/*
 * Proxmox writes a minute's row a little after the minute ends. A sync that recorded its own time
 * as counted stepped over the row before it existed, so one minute of every sync was lost.
 */
it('counts a minute that shows up after the sync that ran in it', function (): void {
    [$_, $node, $server] = createServerModel();
    $server->update(['bandwidth_usage' => 0, 'hydrated_at' => Carbon::createFromTimestamp(1_700_000_000)]);

    $rows = [usageRow(1_700_000_060)];
    Http::fake(['*/rrddata*' => function () use (&$rows) {
        return Http::response(['data' => $rows]);
    }]);

    // The sync runs well after the newest row it can see.
    $this->travelTo(Carbon::createFromTimestamp(1_700_000_125));
    app(ServerUsagesSyncService::class)->handle($node);
    expect($server->refresh()->bandwidth_usage)->toBe(6000);

    $rows[] = usageRow(1_700_000_120);
    app(ServerUsagesSyncService::class)->handle($node);
    app(ServerUsagesSyncService::class)->handle($node);

    expect($server->refresh()->bandwidth_usage)->toBe(12000);
});

it('does not count the traffic of a guest that had the VMID before', function (): void {
    [$_, $node, $server] = createServerModel();
    $created = Carbon::create(2030, 1, 10, 12);
    $this->travelTo($created->copy()->addMinutes(5));
    $server->forceFill(['bandwidth_usage' => 0, 'hydrated_at' => null, 'created_at' => $created])->save();
    Http::fake(['*/rrddata*' => Http::response(['data' => [
        usageRow($created->timestamp - 60),
        usageRow($created->timestamp + 60),
    ]])]);

    app(ServerUsagesSyncService::class)->handle($node);

    expect($server->refresh()->bandwidth_usage)->toBe(6000);
});
