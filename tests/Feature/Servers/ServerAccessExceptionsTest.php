<?php

use App\Enums\Server\ServerLifecycle;
use App\Http\Middleware\Client\Server\AuthenticateServerAccess;
use Illuminate\Support\Facades\Route;

it('lists the images a server awaiting its operating system can install', function (): void {
    [$owner, $_node, $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);
    $image = installableImage();

    // The deferred install screen picks from this list. When the middleware
    // refused it, the picker showed loading cards and never anything else.
    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/settings/image-groups")
        ->assertOk()
        ->assertJsonPath('data.0.definitions.0.uuid', $image->uuid);
});

it('still refuses the rest of the API to a server awaiting its operating system', function (): void {
    [$owner, $_node, $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/backups")
        ->assertConflict();
});

it('names only routes that exist in its exceptions', function (string $name): void {
    // A renamed route leaves a name here that matches nothing, and the route
    // it meant is blocked for every server that isn't ready.
    expect(Route::has($name))->toBeTrue();
})->with(AuthenticateServerAccess::EXCEPT);
