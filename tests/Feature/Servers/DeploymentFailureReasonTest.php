<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Services\Api\CreateApplicationTokenService;

/*
 * Why a step failed, as each audience gets it: the owner a sentence, staff
 * also what the node said, and nobody the raw JSON or a token.
 */

const ARTIFACT_TOKEN = 'eyJhbGciOiJIUzI1NiJ9.eyJ0ZW1wbGF0ZSI6eyJhY3Rpb24iOiJmZXRjaCJ9fQ.c2lnbmF0dXJl';

/** A RequestException's message for a config read of a guest that isn't there. */
function missingConfigMessage(): string
{
    return "Configuration file 'nodes/us-west/qemu-server/109.conf' does not exist:\n"
        ."{\"data\":null,\"message\":\"Configuration file 'nodes/us-west/qemu-server/109.conf' does not exist\\n\"}\n";
}

/** @return array{Server, DeploymentStep} */
function failedInstall(ServerLifecycle $lifecycle = ServerLifecycle::INSTALL_FAILED): array
{
    [, , $server] = createServerModel();
    $server->update(['lifecycle' => $lifecycle]);

    $deployment = Deployment::create([
        'server_id' => $server->id,
        'type' => DeploymentType::INSTALL,
        'status' => DeploymentStatus::FAILED,
        'should_start_on_completion' => false,
        'requested_at' => now(),
        'completed_at' => now(),
    ]);

    $step = $deployment->steps()->create(['name' => 'configure', 'status' => DeploymentStatus::RUNNING]);

    return [$server, $step];
}

it('stores the cleaned message and its cause when a step fails', function () {
    [, $step] = failedInstall();

    $step->markFailed(new RuntimeException(
        'Anchor could not install this guest on pve2: error sending request for url '
        .'(https://pve1.example.com:2115/api/v1/migrations/artifacts/0f0f?token='.ARTIFACT_TOKEN.')',
    ));

    expect($step->fresh())
        ->status->toBe(DeploymentStatus::FAILED)
        ->error_code->toBe('other')
        ->error_message->toBe('Anchor could not install this guest on pve2: error sending request for url (https://pve1.example.com:2115/api/v1/migrations/artifacts/0f0f)');
});

it('gives the owner a sentence and no detail', function () {
    [$server, $step] = failedInstall();
    $step->markFailed(new RuntimeException(missingConfigMessage()));

    $this->actingAs($server->user)
        ->getJson("/api/client/servers/{$server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.steps.data.0.errorCode', 'guest_missing')
        ->assertJsonPath('data.steps.data.0.errorReason', "The server's virtual machine wasn't found on its node.")
        ->assertJsonPath('data.steps.data.0.errorMessage', null);
});

it('also gives an admin what the node said, without its JSON', function () {
    [$server, $step] = failedInstall();
    $step->markFailed(new RuntimeException(missingConfigMessage()));

    $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.steps.data.0.errorReason', "The server's virtual machine wasn't found on its node.")
        ->assertJsonPath('data.steps.data.0.errorMessage', "Configuration file 'nodes/us-west/qemu-server/109.conf' does not exist");
});

it('gives an application token the detail too', function () {
    [$server, $step] = failedInstall();
    $step->markFailed(new RuntimeException('VM is locked (backup)'));
    $token = app(CreateApplicationTokenService::class)->handle(admin(), 'billing')->plainTextToken;

    $this->withToken($token)
        ->getJson("/api/application/servers/{$server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.steps.data.0.errorCode', 'guest_locked')
        ->assertJsonPath('data.steps.data.0.errorMessage', 'VM is locked (backup)');
});

it('cleans a message stored raw before messages were cleaned', function () {
    [$server, $step] = failedInstall();
    $step->update([
        'status' => DeploymentStatus::FAILED,
        'error_code' => null,
        'error_message' => 'HTTP 503 fetching https://pve1.example.com:2115/artifacts/0f0f?token='.ARTIFACT_TOKEN."\n{\"error\":\"storage is full\"}",
    ]);

    $response = $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.steps.data.0.errorCode', 'storage_full')
        ->assertJsonPath('data.steps.data.0.errorMessage', 'HTTP 503 fetching https://pve1.example.com:2115/artifacts/0f0f: storage is full');

    expect($response->getContent())->not->toContain(ARTIFACT_TOKEN);
});

it('says nothing about a step that did not fail', function () {
    [$server, $step] = failedInstall();
    $step->update(['status' => DeploymentStatus::COMPLETED, 'error_message' => 'left over']);

    $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.steps.data.0.errorCode', null)
        ->assertJsonPath('data.steps.data.0.errorReason', null)
        ->assertJsonPath('data.steps.data.0.errorMessage', null);
});

it('lets an admin read why a deletion failed', function () {
    [$server, $step] = failedInstall(ServerLifecycle::DELETION_FAILED);
    $step->deployment->update(['type' => DeploymentType::DELETE]);
    $step->markFailed(new RuntimeException('Proxmox could not stop this guest: VM is locked (backup)'));

    $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.type', 'delete')
        ->assertJsonPath('data.steps.data.0.errorCode', 'guest_locked');
});
