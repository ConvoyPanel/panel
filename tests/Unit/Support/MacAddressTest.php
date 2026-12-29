<?php

use App\Support\MacAddress;

it('writes a MAC the way Proxmox does', function (string $input): void {
    expect(MacAddress::normalize($input))->toBe('BC:24:11:87:BF:59');
})->with([
    'lowercase' => 'bc:24:11:87:bf:59',
    'uppercase' => 'BC:24:11:87:BF:59',
    'dashes' => 'bc-24-11-87-bf-59',
    'dots' => 'bc24.1187.bf59',
    'surrounding spaces' => ' bc:24:11:87:bf:59 ',
]);

it('has no MAC for an empty value', function (?string $input): void {
    expect(MacAddress::normalize($input))->toBeNull();
})->with([null, '', '  ']);

it('leaves a value that is not a MAC for validation to reject', function (): void {
    expect(MacAddress::normalize('not-a-mac'))->toBe('NOT-A-MAC');
});

it('compares MACs regardless of case and separators', function (): void {
    expect(MacAddress::same('bc:24:11:87:bf:59', 'BC-24-11-87-BF-59'))->toBeTrue()
        ->and(MacAddress::same('bc:24:11:87:bf:59', 'BC:24:11:87:BF:5A'))->toBeFalse()
        ->and(MacAddress::same(null, null))->toBeTrue();
});
