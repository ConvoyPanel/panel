<?php

use App\Models\ImageGroup;

it('has no vCPU or memory minimum on an image', function (): void {
    $group = ImageGroup::create(['name' => 'Debian', 'is_admin_only' => false]);

    $this->actingAs(admin())
        ->postJson("/api/admin/image-groups/{$group->uuid}/images", [
            'name' => 'Debian 13',
            'ostype' => 'l26',
            'minimum_cores' => 4,
            'minimum_memory' => 8192,
        ])
        ->assertCreated()
        ->assertJsonMissingPath('data.minimum_cores')
        ->assertJsonMissingPath('data.minimum_memory');

    expect($group->definitions()->sole()->getAttributes())
        ->not->toHaveKeys(['minimum_cores', 'minimum_memory']);
});
