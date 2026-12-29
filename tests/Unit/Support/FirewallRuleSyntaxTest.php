<?php

use App\Support\FirewallRuleSyntax;

it('writes a rule the way Proxmox does', function (): void {
    expect(FirewallRuleSyntax::normalize([
        'protocol' => ' TCP ',
        'destination_port' => '25, 465 , 587, 8000 - 8100',
        'source_address' => '203.0.113.5, 203.0.113.9',
        'comment' => 'a, b',
    ]))->toBe([
        'protocol' => 'tcp',
        'destination_port' => '25,465,587,8000:8100',
        'source_address' => '203.0.113.5,203.0.113.9',
        'comment' => 'a, b',
    ]);
});

it('takes what Proxmox takes', function (array $rule): void {
    expect(FirewallRuleSyntax::problems($rule))->toBe([]);
})->with([
    'nothing' => [[]],
    'a list of ports' => [['protocol' => 'tcp', 'destination_port' => '25,465,8000:8100']],
    'a service name' => [['protocol' => 'udp', 'source_port' => 'domain']],
    'a protocol number' => [['protocol' => '47']],
    'a macro without a protocol' => [['macro' => 'HTTP', 'source_port' => '1024']],
    'a network' => [['source_address' => '203.0.113.0/24']],
    'a range' => [['source_address' => '203.0.113.5-203.0.113.20']],
    'a list' => [['source_address' => '2001:db8::1,2001:db8:1::/48']],
    'an IP set' => [['source_address' => '+dc/office']],
    'an alias' => [['source_address' => 'dc/office']],
]);

it('refuses what Proxmox refuses', function (array $rule, string $field): void {
    expect(array_keys(FirewallRuleSyntax::problems($rule)))->toBe([$field]);
})->with([
    'an unknown protocol' => [['protocol' => 'tpc'], 'protocol'],
    'a port without a protocol' => [['destination_port' => '25'], 'protocol'],
    'a port that is too high' => [['protocol' => 'tcp', 'destination_port' => '70000'], 'destination_port'],
    'a backward range' => [['protocol' => 'tcp', 'destination_port' => '90:80'], 'destination_port'],
    'ports split by spaces' => [['protocol' => 'tcp', 'destination_port' => '25 465'], 'destination_port'],
    'too many ports' => [['protocol' => 'tcp', 'destination_port' => implode(',', range(1, 16))], 'destination_port'],
    'a broken address' => [['source_address' => '203.0.113.300'], 'source_address'],
    'a prefix that is too long' => [['source_address' => '203.0.113.0/33'], 'source_address'],
    'a backward address range' => [['source_address' => '203.0.113.20-203.0.113.5'], 'source_address'],
    'both IP versions' => [['source_address' => '203.0.113.5,2001:db8::1'], 'source_address'],
]);

it('suggests the network for the start of an address', function (string $typed, string $network): void {
    expect(FirewallRuleSyntax::problems(['source_address' => $typed])['source_address'])->toContain($network);
})->with([
    ['203.0.113', '203.0.113.0/24'],
    ['203.0.113.', '203.0.113.0/24'],
    ['10.1', '10.1.0.0/16'],
    ['10', '10.0.0.0/8'],
]);
