<?php

use App\Exceptions\Outbound\BadRedirectException;
use App\Exceptions\Outbound\BlockedDestinationException;
use App\Exceptions\Outbound\UnresolvedHostException;
use App\Support\Outbound\RedirectFollower;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => app()->forgetInstance(RedirectFollower::class));

/** @param array<string, string> $links where each redirects to */
function redirects(array $links): void
{
    Http::fake(fn (Request $request) => isset($links[$request->url()])
        ? Http::response('Moved', 302, ['Location' => $links[$request->url()]])
        : Http::response('the file'));
}

it('gives the address a link ends at', function (): void {
    redirects([
        'https://example.com/latest' => '/releases/13/',
        'https://example.com/releases/13/' => 'https://cdn.example.net/debian-13.iso?signature=a%2Fb',
    ]);
    $follow = fn (string $url) => app(RedirectFollower::class)->follow($url);

    expect($follow('https://example.com/latest'))->toBe('https://cdn.example.net/debian-13.iso?signature=a%2Fb')
        ->and($follow('https://example.com/debian-12.iso'))->toBe('https://example.com/debian-12.iso');
});

it('asks nothing of an address that is not public', function (string $location, string $exception): void {
    fakeDns(['mirror.internal' => ['10.0.0.5'], 'gone.example' => []]);
    redirects(['https://example.com/latest' => $location]);

    expect(fn () => app(RedirectFollower::class)->follow('https://example.com/latest'))->toThrow($exception);
    Http::assertSentCount(1);
})->with([
    'metadata' => ['http://169.254.169.254/latest/meta-data/', BlockedDestinationException::class],
    'a private name' => ['//mirror.internal/os.iso', BlockedDestinationException::class],
    'no such name' => ['https://gone.example/os.iso', UnresolvedHostException::class],
    'FTP' => ['ftp://example.com/os.iso', BadRedirectException::class],
    'no address' => ['http://:80', BadRedirectException::class],
]);

it('checks the link itself too, whose name can lead elsewhere by now', function (): void {
    fakeDns(['example.com' => ['127.0.0.1']]);
    Http::fake();

    expect(fn () => app(RedirectFollower::class)->follow('https://example.com/os.iso'))->toThrow(BlockedDestinationException::class);
    Http::assertNothingSent();
});

it('gives up on a link that never ends', function (): void {
    redirects(['https://example.com/a' => '/b', 'https://example.com/b' => '/a']);

    app(RedirectFollower::class)->follow('https://example.com/a');
})->throws(BadRedirectException::class);

it('leaves a link it cannot reach to the node', function (): void {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    expect(app(RedirectFollower::class)->follow('https://example.com/os.iso'))->toBe('https://example.com/os.iso');
});

it('reads the headers of a real answer, and none of the file', function (): void {
    config(['convoy.outbound.allowed_hosts' => '127.0.0.1']);
    Http::preventStrayRequests(false);
    // Redirects once, and then never stops sending.
    $server = proc_open([PHP_BINARY, '-r', <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $first = stream_socket_accept($server, 10);
        fread($first, 4096);
        fwrite($first, "HTTP/1.1 302 Found\r\nLocation: /os.iso\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($first);
        $second = stream_socket_accept($server, 10);
        fread($second, 4096);
        fwrite($second, "HTTP/1.1 200 OK\r\nContent-Length: 9000000000\r\n\r\n");
        while (@fwrite($second, str_repeat('x', 65536))) {
        }
        PHP], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $address = trim(fgets($pipes[1]));

    try {
        $startedAt = microtime(true);

        expect(app(RedirectFollower::class)->follow("http://{$address}/latest"))->toBe("http://{$address}/os.iso")
            ->and(microtime(true) - $startedAt)->toBeLessThan(3);
    } finally {
        proc_terminate($server);
    }
});
