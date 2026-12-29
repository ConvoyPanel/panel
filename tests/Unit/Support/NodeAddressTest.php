<?php

use App\Support\NodeAddress;

it('keeps the bare address', function (mixed $address, mixed $stored): void {
    expect(NodeAddress::normalize($address))->toBe($stored);
})->with([
    ['pve-01.example.com', 'pve-01.example.com'],
    [' https://pve-01.example.com:2115/api ', 'pve-01.example.com'],
    ['100.64.10.99:2115', '100.64.10.99'],
    ['https://pve-01.example.com/', 'pve-01.example.com'],
    ['2001:db8::7', '2001:db8::7'],
    // Not a port: an IPv6 address may end like this.
    ['2001:db8::2115', '2001:db8::2115'],
    ['[2001:db8::7]:2115', '2001:db8::7'],
    // Another port isn't Anchor's, and is refused rather than dropped.
    ['pve-01.example.com:8006', 'pve-01.example.com:8006'],
    [null, null],
]);
