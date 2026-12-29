<?php

namespace App\Http\Controllers\Client\Servers;

use App\Actions\Server\RebuildServerAction;
use App\Data\Image\ImageGroupData;
use App\Data\Server\Deployments\InstallSettingsData;
use App\Data\Server\LibraryISOData;
use App\Data\Server\MediaMountData;
use App\Data\Server\MountedMediaData;
use App\Data\Server\Proxmox\Config\DiskData;
use App\Data\Server\RenamedServerData;
use App\Data\Server\ServerNetworkSettingsData;
use App\Data\Server\ServerPasswordChangeData;
use App\Data\Server\ServerStorageData;
use App\Data\Server\StorageDeviceData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\AuthenticationType;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\MediaMountState;
use App\Facades\Audit;
use App\Http\Requests\Client\Servers\Settings\MediaRequest;
use App\Http\Requests\Client\Servers\Settings\MountMediaRequest;
use App\Http\Requests\Client\Servers\Settings\ReinstallServerRequest;
use App\Http\Requests\Client\Servers\Settings\RenameServerRequest;
use App\Http\Requests\Client\Servers\Settings\UpdateAuthSettingsRequest;
use App\Http\Requests\Client\Servers\Settings\UpdateBootOrderRequest;
use App\Http\Requests\Client\Servers\Settings\UpdateNetworkRequest;
use App\Models\ImageDefinition;
use App\Models\ImageGroup;
use App\Models\ISO;
use App\Models\Server;
use App\Services\ISOs\ISOResidencyService;
use App\Services\ISOs\PendingMounts;
use App\Services\Servers\AllocationService;
use App\Services\Servers\CloudinitService;
use App\Services\Servers\DisplayConsoleService;
use App\Services\Servers\RebuildCancellationService;
use App\Services\Servers\SerialConsoleService;
use App\Services\Servers\ServerAuthService;
use App\Services\Servers\ServerMediaService;
use App\Services\Servers\ServerNetworkService;
use App\Support\Api\QueryBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\DataCollection;

class SettingsController
{
    public function __construct(
        private ServerAuthService $authService,
        private ConnectionInterface $connection,
        private CloudinitService $cloudinitService,
        private RebuildServerAction $rebuildServerAction,
        private AllocationService $allocationService,
        private SerialConsoleService $serialConsoleService,
        private DisplayConsoleService $displayConsoleService,
        private ServerNetworkService $networkService,
        private ServerMediaService $mediaService,
        private ISOResidencyService $isoResidency,
        private PendingMounts $pendingMounts,
    ) {}

    public function rename(RenameServerRequest $request, Server $server)
    {
        $this->connection->transaction(function () use ($server, $request) {
            $this->cloudinitService->setHostname($server, $request->hostname);

            $server->update($request->validated());
        });

        Audit::record(
            AuditEvent::SERVER_RENAMED,
            subject: $server,
            properties: ['hostname' => $request->hostname],
        );

        return RenamedServerData::from($server);
    }

    public function getImageGroups(Request $request, Server $server)
    {
        $isAdmin = $request->user()->isAdmin();

        $groups = QueryBuilder::for(ImageGroup::query()->orderBy('sort_order')->orderBy('name'))
            ->allowedFilters(['name']);

        if (! $isAdmin) {
            $groups->where('is_admin_only', false);
        }

        // An image with no published version cannot be installed, so
        // offering it would only produce a validation error later.
        $installable = fn ($query) => $query
            ->when(! $isAdmin, fn ($images) => $images->where('is_admin_only', false))
            ->whereHas('versions', fn ($versions) => $versions->where('is_active', true));

        $groups = $groups
            ->whereHas('definitions', $installable)
            // Only the builds a customer may pick: retired ones stay hidden.
            ->with(['definitions' => fn ($query) => $installable($query)->with([
                'versions' => fn ($versions) => $versions->where('is_active', true)
                    ->orderByDesc('version_major')
                    ->orderByDesc('version_minor')
                    ->orderByDesc('version_patch'),
                'provisioners',
            ])])->get();

        return ImageGroupData::collect($groups, DataCollection::class)
            ->include('definitions');
    }

    /** What a rebuild would erase, for whoever has to be told before it starts. */
    public function previewReinstall(Server $server)
    {
        return $this->rebuildServerAction->preview($server);
    }

    public function reinstall(ReinstallServerRequest $request, Server $server)
    {
        $kept = $this->rebuildServerAction->prepare($server);
        $preview = $this->rebuildServerAction->preview($server);

        // Left out, the rebuilt server keeps the keys it has. An empty list clears them.
        $sshKeys = $request->validated('ssh_keys');

        if (blank($request->validated('account_password')) && ($sshKeys ?? $kept->sshKeyLines()) === []) {
            throw ValidationException::withMessages([
                'account_password' => $sshKeys === null
                    ? __('Set a password or add SSH keys. The server has no keys to keep.')
                    : __('Set a password or add SSH keys.'),
            ]);
        }

        $this->connection->transaction(function () use ($server, $request, $kept, $sshKeys) {
            // Somebody else the server is shared with may have been faster.
            $server = Server::query()->lockForUpdate()->findOrFail($server->id);
            $this->rebuildServerAction->assertAvailable($server);

            $image = ImageDefinition::where('uuid', '=', $request->image_uuid)->firstOrFail();
            $version = $image->offeredVersion($request->input('image_version_uuid'));

            $deployment = $server->deployments()->create([
                'image_definition_id' => $image->id,
                'image_version_id' => $version?->id,
                // The only thing that goes by it is what the panel and webhooks call it.
                'type' => $server->isReady() ? DeploymentType::REINSTALL : DeploymentType::INSTALL,
                'status' => DeploymentStatus::PENDING,
                'should_start_on_completion' => $request->boolean('should_start_on_completion'),
                'requested_at' => now(),
                'context' => (new InstallSettingsData(
                    imageVersionUuid: $request->input('image_version_uuid'),
                    // The ones it keeps too, for another try after this one failed.
                    sshKeys: $sshKeys ?? $kept->sshKeyLines(),
                    provisionerFields: $request->validated('provisioner_fields') ?? [],
                ))->toContext($request->user()),
            ]);

            $this->rebuildServerAction->execute(
                $deployment,
                $request->account_password,
                $request->validated('provisioner_fields') ?? [],
                $sshKeys === null ? null : implode("\n", $sshKeys),
                $kept,
            );

            // Inside the transaction: a reinstall that rolls back must not leave a record
            // claiming it happened. The account password is deliberately not recorded.
            Audit::record(
                AuditEvent::SERVER_REINSTALLED,
                subject: $server,
                properties: [
                    'image' => $image->name,
                    'image_uuid' => $image->uuid,
                    'image_version' => $version?->version,
                    'should_start_on_completion' => $request->boolean('should_start_on_completion'),
                ],
            );
        });

        return $preview->toResponse($request)->setStatusCode(202);
    }

    /** Only while the image downloads. After that the old system is gone. */
    public function cancelReinstall(Server $server, RebuildCancellationService $cancellation)
    {
        $deployment = $cancellation->cancel($server);

        Audit::record(
            AuditEvent::SERVER_REINSTALL_CANCELED,
            subject: $server,
            properties: ['image' => $deployment->imageDefinition?->name],
        );

        return response()->noContent();
    }

    public function getStorage(Server $server)
    {
        // Both halves come out of one config read. Asking the service for disks
        // and boot order separately would issue the same PVE request twice.
        $config = $this->allocationService->getConfig($server);
        $devices = $config->disks->values()->map(fn (DiskData $disk): StorageDeviceData => StorageDeviceData::fromDisk($disk));
        $names = ISO::namesOf($devices->pluck('mediaName')->filter());

        return new ServerStorageData(
            devices: $devices->each(function (StorageDeviceData $device) use ($names) {
                $device->mediaName = $names[$device->mediaName] ?? $device->mediaName;
            }),
            bootOrder: $config->bootOrder
                ->map(fn (DiskData $disk): string => $disk->interface->value)
                ->values()
                ->all(),
        );
    }

    public function updateBootOrder(UpdateBootOrderRequest $request, Server $server)
    {
        $this->allocationService->setBootOrder($server, $request->validated('boot_order'));

        Audit::record(
            AuditEvent::SERVER_BOOT_ORDER_UPDATED,
            subject: $server,
            properties: ['order' => $request->validated('boot_order')],
        );

        return response()->noContent();
    }

    public function getSerialConsole(Server $server)
    {
        return $this->serialConsoleService->status($server);
    }

    public function enableSerialConsole(Server $server)
    {
        $result = $this->serialConsoleService->enable($server);

        Audit::record(AuditEvent::SERVER_CONSOLE_SERIAL_ENABLED, subject: $server);

        return $result;
    }

    public function getDisplayConsole(Server $server)
    {
        return $this->displayConsoleService->status($server);
    }

    public function enableDisplayConsole(Server $server)
    {
        $result = $this->displayConsoleService->enable($server);

        Audit::record(AuditEvent::SERVER_CONSOLE_DISPLAY_ENABLED, subject: $server);

        return $result;
    }

    public function getMedia(Request $request, Server $server)
    {
        $isAdmin = $request->user()->isAdmin();
        $mounted = $this->mediaService->mounted($server)->keyBy('volume');

        // Every ISO in the library is offerable on every node: whether this
        // node happens to hold the file yet is settled at mount time, not here.
        $query = ISO::query();

        if (! $isAdmin) {
            $query->where('is_admin_only', '=', false);
        }

        $isos = $query->get()->map(function (ISO $iso) use ($server, $isAdmin, $mounted) {
            // Matched on the backing volume, the same way mount and unmount locate it.
            $state = $mounted->get($this->isoResidency->volume($server->node, $iso))?->state;
            $pending = $state === null ? $this->pendingMounts->find($server, $iso) : null;

            return LibraryISOData::fromModel(
                $iso,
                match (true) {
                    $pending === null => $state,
                    $pending['error'] === null => MediaMountState::COPYING,
                    default => MediaMountState::FAILED,
                },
                $pending[$isAdmin ? 'error' : 'customer_error'] ?? null,
                isRestartPending: $pending !== null && $pending['error'] === null && ($pending['restarts'] ?? false),
            );
        });

        return LibraryISOData::collect($isos->all(), DataCollection::class);
    }

    /** The ISOs in the server's drives, also ones the library doesn't have any more. */
    public function getMountedMedia(Server $server)
    {
        return MountedMediaData::collect($this->mediaService->mounted($server), DataCollection::class);
    }

    public function ejectMedia(Server $server, string $drive)
    {
        $name = $this->mediaService->eject($server, $drive);

        Audit::record(
            AuditEvent::SERVER_MEDIA_UNMOUNTED,
            subject: $server,
            properties: ['iso' => $name, 'drive' => $drive],
        );

        return response()->noContent();
    }

    /*
     * {iso} is resolved globally by uuid here, not through {server}, and that
     * is the design rather than an oversight: the library is panel-wide, so
     * every ISO is offerable on every node and there is no node_id left to
     * scope against. The gate that does apply is visibility, and MediaRequest
     * applies it to both of these. Their opt-out from scoped route-model
     * binding is recorded in RouteScopingTest.
     */

    public function mountMedia(MountMediaRequest $request, Server $server, ISO $iso)
    {
        // The node may never have seen this ISO. Fetching it is part of
        // mounting rather than something an admin has to arrange in advance.
        $state = $this->mediaService->mount($server, $iso, $request->boolean('restart'));

        Audit::record(
            AuditEvent::SERVER_MEDIA_MOUNTED,
            subject: $server,
            properties: ['iso' => $iso->name, 'iso_uuid' => $iso->uuid],
        );

        return new MediaMountData($state);
    }

    public function unmountMedia(MediaRequest $request, Server $server, ISO $iso)
    {
        $this->mediaService->unmount($server, $iso);

        Audit::record(
            AuditEvent::SERVER_MEDIA_UNMOUNTED,
            subject: $server,
            properties: ['iso' => $iso->name, 'iso_uuid' => $iso->uuid],
        );

        return response()->noContent();
    }

    public function getNetworkSettings(Server $server)
    {
        return new ServerNetworkSettingsData(
            nameservers: $this->cloudinitService->getNameservers($server),
        );
    }

    public function updateNetworkSettings(UpdateNetworkRequest $request, Server $server)
    {
        // Cleared, the server goes back to the ones it would be built with.
        $this->cloudinitService->setNameservers(
            $server,
            $request->nameservers ?: $this->cloudinitService->defaultNameservers(
                $server,
                $this->networkService->getPrimaryAddresses($server),
            ),
        );

        Audit::record(
            AuditEvent::SERVER_NETWORK_SETTINGS_UPDATED,
            subject: $server,
            properties: ['nameservers' => $request->nameservers],
        );

        return new ServerNetworkSettingsData(
            nameservers: $this->cloudinitService->getNameservers($server),
        );
    }

    public function getAuthSettings(Server $server)
    {
        return $this->authService->getSettings($server);
    }

    public function updateAuthSettings(UpdateAuthSettingsRequest $request, Server $server)
    {
        $type = AuthenticationType::from($request->type);

        // Each says whether the guest already has the change, so the panel can tell the user what
        // is left to do.
        $result = $type === AuthenticationType::KEY
            ? $this->authService->changeSSHKeys($server, $request->ssh_keys)
            : new ServerPasswordChangeData($this->authService->setPassword($server, $request->password));

        // The type and, for keys, how many were set — never the password or the key material.
        Audit::record(
            AuditEvent::SERVER_AUTH_SETTINGS_UPDATED,
            subject: $server,
            properties: array_filter([
                'type' => $type->value,
                // `ssh_keys` is one newline-separated string, not a list.
                'ssh_key_count' => $type === AuthenticationType::KEY
                    ? count(array_filter(
                        preg_split('/\R/', (string) $request->ssh_keys),
                        fn (string $key): bool => trim($key) !== '',
                    ))
                    : null,
            ], fn ($value): bool => $value !== null),
        );

        return $result;
    }
}
