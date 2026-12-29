<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\ImageGroup;

it('records only the fields an image group update changed', function (): void {
    $group = ImageGroup::create(['name' => 'Before', 'is_admin_only' => false]);

    $this->travel(5)->seconds();

    $this->actingAs(admin())
        ->putJson("/api/admin/image-groups/{$group->uuid}", [
            'name' => 'After',
            'description' => null,
            'icon' => null,
            'is_admin_only' => false,
        ])
        ->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_IMAGE_GROUP_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});

it('lists groups and their images by sort order, then name', function (): void {
    $later = ImageGroup::create(['name' => 'Alpine', 'is_admin_only' => false, 'sort_order' => 5]);
    $first = ImageGroup::create(['name' => 'Ubuntu', 'is_admin_only' => false]);

    foreach (['Zeta' => 0, 'Beta' => 2, 'Alpha' => 2] as $name => $order) {
        $first->definitions()->create(['name' => $name, 'ostype' => 'l26', 'sort_order' => $order]);
    }

    $this->actingAs(admin())
        ->getJson('/api/admin/image-groups?include=definitions')
        ->assertOk()
        ->assertJsonPath('data.0.uuid', $first->uuid)
        ->assertJsonPath('data.1.uuid', $later->uuid);

    $this->actingAs(admin())
        ->getJson("/api/admin/image-groups/{$first->uuid}/images")
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Zeta')
        ->assertJsonPath('data.1.name', 'Alpha')
        ->assertJsonPath('data.2.name', 'Beta');

    $this->actingAs(admin())
        ->putJson("/api/admin/image-groups/{$later->uuid}", [
            'name' => 'Alpine',
            'description' => null,
            'icon' => null,
            'is_admin_only' => false,
            'sort_order' => 0,
        ])
        ->assertOk()
        ->assertJsonPath('data.sort_order', 0);

    $this->actingAs(admin())
        ->getJson('/api/admin/image-groups')
        ->assertJsonPath('data.0.uuid', $later->uuid);
});
