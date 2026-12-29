<?php

use App\Support\IpAddress;

it('writes an address in its shortest form', function (string $input, string $expected): void {
    expect(IpAddress::normalize($input))->toBe($expected);
})->with([
    'expanded IPv6' => ['2001:0db8:0000:0000:0000:0000:0000:0001', '2001:db8::1'],
    'uppercase IPv6' => ['2001:DB8::1', '2001:db8::1'],
    'IPv4' => ['192.0.2.1', '192.0.2.1'],
]);

it('leaves anything else for validation to refuse', function (mixed $input): void {
    expect(IpAddress::normalize($input))->toBe($input);
})->with(['garbage', '', null, [['192.0.2.1']]]);

it('compares addresses however each is written', function (): void {
    expect(IpAddress::same('2001:db8::', '2001:0DB8:0:0:0:0:0:0'))->toBeTrue()
        ->and(IpAddress::same('2001:db8::', '2001:db8:1::'))->toBeFalse();
});
