<?php

use App\Exceptions\Outbound\BlockedDestinationException;
use App\Exceptions\Outbound\UnresolvedHostException;
use App\Support\Outbound\DestinationGuard;

function destination(string $url): ?string
{
    return app(DestinationGuard::class)->addressFor($url);
}

it('refuses an address that is not public', function (string $host) {
    destination("http://{$host}/");
})->throws(BlockedDestinationException::class)->with([
    '0.0.0.0', '10.0.0.1', '100.64.0.1', '100.127.255.254', '127.0.0.1', '169.254.169.254', '172.16.0.1',
    '172.31.255.255', '192.168.1.1', '198.18.0.1', '224.0.0.1', '255.255.255.255',
    '[::]', '[::1]', '[fc00::1]', '[fd7a:115c:a1e0::1]', '[fd00:ec2::254]', '[fe80::1]', '[ff02::1]',
    'IPv4 inside IPv6' => '[::ffff:127.0.0.1]',
    'NAT64' => '[64:ff9b::7f00:1]',
    '6to4' => '[2002:7f00:1::]',
    'Teredo' => '[2001::1]',
]);

it('lets a public address through', function (string $host, string $address) {
    expect(destination("https://{$host}:8443/hook"))->toBe($address);
})->with([
    ['1.1.1.1', '1.1.1.1'],
    ['[2606:4700:4700::1111]', '2606:4700:4700::1111'],
    ['example.com', '93.184.216.34'],
]);

it('refuses a name that leads somewhere private, or nowhere', function () {
    // What the system resolver makes of these spellings of 127.0.0.1.
    fakeDns(['2130706433' => ['127.0.0.1'], '0x7f.1' => ['127.0.0.1'], 'web' => ['172.18.0.3'], 'gone.example' => []]);

    foreach (['2130706433', '0x7f.1', 'web'] as $host) {
        expect(fn (): ?string => destination("http://{$host}/"))->toThrow(BlockedDestinationException::class);
    }

    expect(fn (): ?string => destination('http://gone.example/'))->toThrow(UnresolvedHostException::class);
});

it('allows what the operator listed', function () {
    config(['convoy.outbound.allowed_hosts' => 'Billing.internal, 10.20.0.0/16,fd00:1::/32, 192.168.1.9']);
    fakeDns(['other.internal' => ['10.21.0.1'], 'erp.internal' => ['10.20.3.4']]);

    // By name: whatever it resolves to, so there's no address to hold it to.
    expect(destination('http://billing.internal/'))->toBeNull()
        ->and(destination('http://erp.internal/'))->toBe('10.20.3.4')
        ->and(destination('http://192.168.1.9/'))->toBe('192.168.1.9')
        ->and(destination('http://[fd00:1::5]/'))->toBe('fd00:1::5')
        ->and(fn (): ?string => destination('http://other.internal/'))->toThrow(BlockedDestinationException::class);
});
