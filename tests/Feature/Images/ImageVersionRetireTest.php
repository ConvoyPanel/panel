<?php

use App\Enums\Image\ImageDiskRole;
use App\Models\ImageDefinition;
use App\Models\ImageGroup;
use App\Models\ImageVersion;

/**
 * @return array{0: string, 1: ImageDefinition, 2: ImageVersion}
 */
function retireChain(): array
{
    $group = ImageGroup::create(['name' => 'Debian']);
    $definition = ImageDefinition::create([
        'image_group_id' => $group->id,
        'name' => 'Debian 13',
        'ostype' => 'l26',
    ]);
    $version = $definition->versions()->create([
        'version' => '1.0.0',
        'is_active' => true,
        'disks' => [[
            'slot' => 'scsi0',
            'role' => ImageDiskRole::SYSTEM->value,
            'url' => 'https://example.invalid/disk.qcow2',
            'path' => null,
            'sha256' => str_repeat('b', 64),
            'size' => 1024,
            'virtual_size' => 2048,
            'format' => 'qcow2',
        ]],
    ]);

    return [
        "/api/admin/image-groups/{$group->uuid}/images/{$definition->uuid}/versions/{$version->uuid}",
        $definition,
        $version,
    ];
}

it('retires and restores a version with only the flag', function (): void {
    [$url, $definition, $version] = retireChain();

    $this->actingAs(admin())
        ->putJson($url, ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    expect($version->fresh()->is_active)->toBeFalse()
        ->and($definition->latestVersion())->toBeNull();

    $this->actingAs(admin())
        ->putJson($url, ['is_active' => true])
        ->assertOk()
        ->assertJsonPath('data.is_active', true);

    expect($definition->latestVersion()?->is($version))->toBeTrue();
});

it('needs the flag to update a version', function (): void {
    [$url] = retireChain();

    $this->actingAs(admin())
        ->putJson($url, [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('is_active');
});
