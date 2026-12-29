<?php

use App\Data\Server\Proxmox\Migration\MigrationPreconditionData;

/** A preflight answer as it comes off the wire, decoded the way the client decodes it. */
function preconditionsFromJson(string $json): MigrationPreconditionData
{
    return MigrationPreconditionData::fromRaw(json_decode($json, true));
}

it('reads the empty entry PVE 9.3 adds for an allowed node as no refusal', function (): void {
    // GET /nodes/us-west/qemu/115/migrate on PVE 9.3.1, as the QA cluster answered it.
    $preconditions = preconditionsFromJson(<<<'JSON'
        {
            "running": 0,
            "allowed_nodes": ["us-southeast-2"],
            "not_allowed_nodes": {"us-southeast-2": {}},
            "local_disks": [],
            "local_resources": [],
            "mapped-resources": [],
            "mapped-resource-info": {},
            "has-dbus-vmstate": 0
        }
        JSON);

    expect($preconditions->blockerFor('us-southeast-2'))->toBeNull()
        ->and($preconditions->allowedNodes)->toBe(['us-southeast-2'])
        ->and($preconditions->notAllowedNodes)->toBe([]);
});

it('keeps a refusal that names a storage', function (): void {
    // The shape before 9.3: only refused nodes have an entry.
    $preconditions = preconditionsFromJson(<<<'JSON'
        {
            "running": 1,
            "allowed_nodes": ["pve2"],
            "not_allowed_nodes": {"pve3": {"unavailable_storages": ["local-lvm"]}},
            "local_disks": [],
            "local_resources": []
        }
        JSON);

    expect($preconditions->blockerFor('pve2'))->toBeNull()
        ->and($preconditions->blockerFor('pve3')?->summary())->toBe('Storage local-lvm is not available there.');
});

it('keeps a refusal from an HA rule', function (): void {
    $preconditions = preconditionsFromJson(<<<'JSON'
        {
            "allowed_nodes": [],
            "not_allowed_nodes": {"pve3": {"blocking-ha-resources": [{"sid": "vm:101", "cause": "node-affinity"}]}}
        }
        JSON);

    expect($preconditions->blockerFor('pve3')?->summary())->toBe('Held by HA rules on vm:101.');
});

it('tells an accepted member from a refused one in the same 9.3 answer', function (): void {
    $preconditions = preconditionsFromJson(<<<'JSON'
        {
            "allowed_nodes": ["pve2"],
            "not_allowed_nodes": {"pve2": {}, "pve3": {"unavailable_storages": ["tank"]}}
        }
        JSON);

    expect($preconditions->blockerFor('pve2'))->toBeNull()
        ->and($preconditions->blockerFor('pve3'))->not->toBeNull()
        ->and(array_keys($preconditions->notAllowedNodes))->toBe(['pve3']);
});

it('still refuses a node whose entry has a reason it does not know', function (): void {
    // A later PVE may add a key the panel can't summarize. The node is still
    // refused; it just gets the generic sentence.
    $preconditions = preconditionsFromJson('{"not_allowed_nodes": {"pve3": {"some-new-check": ["x"]}}}');

    expect($preconditions->blockerFor('pve3'))->not->toBeNull()
        ->and($preconditions->blockerFor('pve3')->summary())->toBeNull();
});

it('reads an entry whose lists are all empty as no refusal', function (): void {
    $preconditions = preconditionsFromJson(
        '{"not_allowed_nodes": {"pve3": {"unavailable_storages": [], "blocking-ha-resources": []}}}',
    );

    expect($preconditions->blockerFor('pve3'))->toBeNull();
});

it('does not refuse a node PVE lists as allowed', function (): void {
    $preconditions = preconditionsFromJson(
        '{"allowed_nodes": ["pve2"], "not_allowed_nodes": {"pve2": {"unavailable_storages": ["local-lvm"]}}}',
    );

    expect($preconditions->blockerFor('pve2'))->toBeNull();
});

it('reads a single-member cluster that sends neither list', function (): void {
    // No other member to judge, so PVE leaves both lists out.
    $preconditions = preconditionsFromJson('{"running": 0, "local_disks": [], "local_resources": []}');

    expect($preconditions->allowedNodes)->toBe([])
        ->and($preconditions->notAllowedNodes)->toBe([])
        ->and($preconditions->blockerFor('pve2'))->toBeNull();
});
