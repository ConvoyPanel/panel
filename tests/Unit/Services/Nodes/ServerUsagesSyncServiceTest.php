<?php

use App\Services\Nodes\ServerUsagesSyncService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('can sync server usages', function () {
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
it('adds to the usage as it stands when the sync writes, not as it was read', function () {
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
