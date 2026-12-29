<?php

use App\Models\User;

/*
 * Laravel answers with "No query results for model [App\Models\Server] …", which names a class and
 * is never translated.
 */

it('says that a record was not found without naming its class', function (): void {
    $this->actingAs(admin())
        ->getJson('/api/admin/servers/999999')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found', 'code' => 'not_found']);
});

it('says it in the language of the person asking', function (): void {
    app('translator')->addLines(['*.Not found' => 'Nicht gefunden'], 'de');

    $this->actingAs(User::factory()->create(['locale' => 'de']))
        ->getJson('/api/client/v1/servers/00000000-0000-0000-0000-000000000000')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Nicht gefunden', 'code' => 'not_found']);
});

it('keeps the message of a not found that says something else', function (): void {
    $this->actingAs(admin())
        ->getJson('/api/nowhere')
        ->assertNotFound()
        ->assertJsonMissing(['message' => 'Not found']);
});
