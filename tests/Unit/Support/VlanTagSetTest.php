<?php

use App\Support\VlanTagSet;

it('reads the lists Proxmox writes', function (string $list, string $stored): void {
    expect(VlanTagSet::parse($list)->toString())->toBe($stored);
})->with([
    'one range' => ['2-4094', '2-4094'],
    'spaces' => ['2 4 100-200', '2,4,100-200'],
    'commas and semicolons' => ['100-200,4;2', '2,4,100-200'],
    'overlapping ranges' => ['10-20 15-30 31', '10-31'],
    'reversed range' => ['20-10', '10-20'],
    'out of range' => ['0-5 4090-5000', '1-5,4090-4094'],
]);

it('treats a missing or unreadable list as the default', function (?string $list): void {
    expect(VlanTagSet::parse($list)->toString())->toBe(VlanTagSet::DEFAULT);
})->with([null, '', '   ', 'trunk', '5000']);

it('checks a tag against the list', function (): void {
    $tags = VlanTagSet::parse('10 20 100-200');

    expect($tags->contains(10))->toBeTrue()
        ->and($tags->contains(150))->toBeTrue()
        ->and($tags->contains(11))->toBeFalse()
        ->and($tags->contains(201))->toBeFalse();
});

it('describes the list for a message', function (string $list, string $description): void {
    expect(VlanTagSet::parse($list)->describe())->toBe($description);
})->with([
    ['2-4094', '2–4094'],
    ['10 20', '10 and 20'],
    ['10 20 100-200', '10, 20 and 100–200'],
]);
