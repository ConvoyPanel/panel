<?php

use App\Data\Server\Proxmox\Activity\TaskLogData;
use App\Models\Node;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Servers\ServerBuildService;

/** Feed $lines to getDownloadProgress as the task's log. */
function downloadProgressFrom(array $lines): array
{
    $client = Mockery::mock(ProxmoxActivityClient::class);
    $client->shouldReceive('setNode')->andReturnSelf();
    $client->shouldReceive('getLogsByTask')->andReturn(
        collect($lines)->map(fn (string $text, int $i) => new TaskLogData($i + 1, $text)),
    );
    app()->instance(ProxmoxActivityClient::class, $client);

    return app(ServerBuildService::class)->getDownloadProgress(new Node, 'UPID:download');
}

/** The head of a real `download-url` log from a PVE 9.2 node. */
const WGET_HEAD = [
    'downloading https://cdn.example/image.qcow2 to /var/lib/vz/import/image.qcow2',
    '--2026-12-06 21:55:12--  https://cdn.example/image.qcow2',
    'HTTP request sent, awaiting response... 200 OK',
    'Length: 10447618048 (9.7G)',
    "Saving to: '/var/lib/vz/import/image.qcow2.tmp_dwnl.2629619'",
];

it('reads the total from Length and the progress from the latest dot line', function (): void {
    expect(downloadProgressFrom([
        ...WGET_HEAD,
        '     0K ........ ........ ........ ........  0% 33.1M 5m0s',
        '2260992K ........ ........ ........ ........ 22% 19.6M 3m59s',
        '2293760K ........ ........ ........ ........ 22% 45.6M 3m57s',
    ]))->toBe([2293760 * 1024, 10447618048]);
});

it('takes the percentage when it is further along than the line offset', function (): void {
    expect(downloadProgressFrom([
        ...WGET_HEAD,
        '10190848K ........ ........ ........ .......                100% 40.5M=4m50s',
    ]))->toBe([10447618048, 10447618048]);
});

it('reports nothing before the first dot line arrives', function (): void {
    expect(downloadProgressFrom(WGET_HEAD))->toBe([0, 10447618048]);
});

it('keeps the offset when the server sent no length', function (): void {
    expect(downloadProgressFrom([
        'Length: unspecified [application/octet-stream]',
        ' 32768K ........ ........ ........ ........ 31.3M',
    ]))->toBe([32768 * 1024, 0]);
});
