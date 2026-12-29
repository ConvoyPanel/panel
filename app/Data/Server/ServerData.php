<?php

namespace App\Data\Server;

use App\Data\Node\NodeData;
use App\Data\Transformers\JsonObjectTransformer;
use App\Enums\Admin\AdminPermission;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\ServerPermission;
use App\Models\Server;
use App\Models\SystemActor;
use App\Models\User;
use App\Services\Nodes\GuestStateCache;
use App\Services\Servers\ConnectAddressService;
use App\Services\Servers\OveragePenaltyResolver;
use App\Services\Servers\UnfinishedMigrationService;
use App\Support\Api\Area;
use App\Support\Viewer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\LoadRelation;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;
use Spatie\LaravelData\Optional;

#[MapInputName(SnakeCaseMapper::class)]
class ServerData extends Data
{
    public function __construct(
        public int $id,
        public string $uuid,
        public string $uuidShort,
        /** The id an integration knows this server by. Staff only, like the flag below. */
        public ?string $externalId,
        /** @var list<string>|null The tags policies can cover it by. Staff only: null for anyone else. */
        public ?array $tags,
        public int $userId,
        public int $nodeId,
        public int $vmid,
        public string $hostname,
        public string $name,
        public ?string $description,
        /**
         * Where Convoy has this server in its provisioning lifecycle.
         *
         * One of three independent facts about a server's condition, none of which is
         * derived from the others -- see `$suspendedAt` and `$powerState`.
         */
        public ServerLifecycle $lifecycle,
        /**
         * When the server was administratively suspended, or null if it isn't.
         *
         * Kept apart from `$lifecycle` on purpose: suspension coexists with any stage, so a
         * suspended server still reports the lifecycle it was in. Consumers deciding whether
         * a server is usable have to check both.
         */
        public ?CarbonImmutable $suspendedAt,
        /** What the owner was told about why. Null when no reason was given, and for anyone the server is shared with. */
        public ?string $suspensionReason,
        /**
         * When this server was flagged for a human, why, and the values the
         * frontend words the reason with (see ServerFlagReason). Admin-only:
         * the properties name nodes and bridges, and all three read as null to
         * clients (same treatment as BackupEloquentData::$errorMessage).
         */
        public ?CarbonImmutable $flaggedAt,
        public ?ServerFlagReason $flagReason,
        /** @var array<string, mixed>|null */
        #[WithTransformer(JsonObjectTransformer::class)]
        public ?array $flagProperties,
        /**
         * Power state as of the last poll, or null for "we cannot say".
         *
         * The hypervisor's fact, not Convoy's: it says whether the guest is running right
         * now and nothing about whether the server is built or suspended. Read from the
         * poller's cache -- never from PVE, so a list of servers on a dead node costs
         * nothing to draw. Null while the node doesn't answer: what it last said may be over.
         * Null too for a VM that isn't recognized as the server's.
         */
        public ?PowerState $powerState,
        /**
         * Whether the server's node failed its last check. Live state, the console, power and
         * the firewall all go through the node, so none of them work until it answers again.
         * From the poller's record, like `$powerState`; "not checked lately" is false.
         */
        public bool $isNodeUnreachable,
        /** Whether the node answers but doesn't have the server's VM. Nothing works until it's restored. */
        public bool $isGuestMissing,
        /**
         * Whether the VM at the server's VMID may be another one's, so Convoy leaves it alone and says
         * nothing about it. Nothing works until an administrator has settled whose it is.
         */
        public bool $isGuestUnrecognized,
        /** Whether its VM still has the network of the node it was moved from. It can't be started until the new one is written. */
        public bool $isNetworkPending,
        /**
         * Whether its last migration got the VM to another node, but not the server. Nothing but
         * finishing that migration helps, and deleting the server deletes the VM there.
         */
        public bool $isSwitchPending,
        public ServerLimitsData $limits,
        /** Bytes. */
        public int $bandwidthUsage,
        /**
         * Whether the node has a storage capable of holding backups. Without one
         * BackupCreationService refuses the request, so the client needs to know
         * before it offers the action rather than after the form is submitted.
         */
        public bool $hasBackupStorage,
        /** The day of the month (1–31) the bandwidth quota starts over. */
        public int $bandwidthResetDay,
        /** When it does so next. */
        public CarbonImmutable $bandwidthResetsAt,
        /** What the server itself sets for when its bandwidth is used up. Null follows its node. */
        public ?OveragePenaltyData $overagePenalty,
        /** What happens when its bandwidth is used up: its own setting, or else its node's or the panel's. */
        public OveragePenaltyData $effectiveOveragePenalty,
        /**
         * What was changed while the server ran and only counts after a restart. Empty when nothing
         * waits for one.
         *
         * @var DataCollection<int, PendingChangeData>
         */
        public DataCollection $pendingChanges,
        public CarbonImmutable $createdAt,
        /**
         * Whether the account this payload was built for owns the server, and what it may do on
         * it. A sub-user gets the server's own permission list; the owner gets all of them.
         *
         * Here rather than on a second request because every server screen needs it to decide
         * which tabs and buttons exist, and a page that renders a control the API will refuse is
         * worse than one that never offered it.
         */
        public bool $isOwner,
        /** @var list<ServerPermission> */
        public array $permissions,
        /** Staff only: it has the node's address and capacity. Left out for anyone else. */
        #[LoadRelation]
        public Lazy|NodeData $node,
        /**
         * Who the server belongs to. Staff only, and only where the caller loaded `user`: the
         * admin list does, so it can name each owner without a request per row. A customer
         * viewing a server shared with them is never told whose account it is.
         */
        public Optional|ServerOwnerData $owner = new Optional,
        /**
         * The name of the admin who suspended it, null for an integration. Staff only, and only
         * on a single server that is suspended.
         */
        public Optional|string|null $suspendedBy = new Optional,
        /**
         * The image it was last installed from, where the caller loaded `imageDefinition.group`.
         * Null when nothing is on record: a server imported as it was, or one older than the
         * deployment history this was first copied from.
         */
        public Lazy|ServerImageData|null $image = null,
        /** What a search found it by, when that isn't its name. */
        public Optional|ServerMatchData $match = new Optional,
        /**
         * Where people reach it: an address, or an address and port for a server behind its
         * node's. Only where the caller loaded `addresses`. Null without any.
         */
        public Lazy|string|null $address = null,
        /**
         * The node it waits to move to, by name, while other servers move before it. Staff only,
         * and only where the caller loaded `queuedMigration.node`.
         */
        public Optional|string|null $waitsToMoveTo = new Optional,
        /**
         * The VMs with its UUID, while its own node doesn't have it. Staff only, and only on a
         * single server.
         *
         * @var list<GuestLocationData>
         */
        public Optional|array $guestLocations = new Optional,
        /** The addresses and ports moves replaced. Null once dismissed. */
        public ?ServerAddressChangeData $addressChange = null,
        /**
         * The size of every disk in bytes, the system disk first. Only on a single server.
         *
         * @var list<int>
         */
        public Lazy|array $diskSizes = [],
        /**
         * Every address and port forward it has, `$address` first. Staff only, and only where the
         * caller loaded `addresses`.
         */
        #[DataCollectionOf(ConnectAddressData::class)]
        public Lazy|DataCollection|null $addresses = null,
    ) {}

    public static function fromModel(Server $server): self
    {
        $viewer = self::viewer();
        $isNodeUnreachable = $server->node->currentStatus() === NodeStatus::UNREACHABLE;
        $isGuestMissing = $server->flag_reason === ServerFlagReason::GUEST_MISSING;
        $isGuestUnrecognized = $server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH;

        $data = new self(
            id: $server->id,
            uuid: $server->uuid,
            uuidShort: $server->uuid_short,
            externalId: self::viewerIsStaff() ? $server->external_id : null,
            tags: self::viewerIsStaff() ? $server->tags : null,
            userId: $server->user_id,
            nodeId: $server->node_id,
            vmid: $server->vmid,
            hostname: $server->hostname,
            name: $server->name,
            description: $server->description,
            lifecycle: self::lifecycleFor($server),
            suspendedAt: $server->suspended_at,
            suspensionReason: self::viewerIsStaff() || $viewer?->id === $server->user_id
                ? $server->suspension_reason
                : null,
            flaggedAt: self::viewerIsStaff() ? $server->flagged_at : null,
            flagReason: self::viewerIsStaff() ? $server->flag_reason : null,
            flagProperties: self::viewerIsStaff() ? $server->flag_properties : null,
            powerState: $isNodeUnreachable || $isGuestMissing || $isGuestUnrecognized ? null : app(GuestStateCache::class)->stateFor($server),
            isNodeUnreachable: $isNodeUnreachable,
            isGuestMissing: $isGuestMissing,
            isGuestUnrecognized: $isGuestUnrecognized,
            isNetworkPending: $server->isNetworkPending(),
            isSwitchPending: UnfinishedMigrationService::isSwitchPending($server),
            limits: ServerLimitsData::fromModel($server),
            bandwidthUsage: (int) ($server->bandwidth_usage ?? 0),
            hasBackupStorage: $server->node->hasBackupStorage(),
            bandwidthResetDay: $server->bandwidthResetDay(),
            bandwidthResetsAt: $server->bandwidthResetsAt(),
            overagePenalty: $server->overage_penalty,
            effectiveOveragePenalty: app(OveragePenaltyResolver::class)->for($server),
            pendingChanges: PendingChangeData::forServer($server),
            createdAt: CarbonImmutable::parse($server->created_at),
            isOwner: $viewer !== null && $viewer->id === $server->user_id,
            permissions: self::permissionsFor($server, $viewer),
            node: Lazy::when(
                fn (): bool => self::viewerIsStaff() && $server->relationLoaded('node'),
                fn () => NodeData::from($server->node),
            ),
            owner: self::viewerIsStaff() && $server->relationLoaded('user') && $server->user !== null
                ? ServerOwnerData::fromModel($server->user)
                : new Optional,
            suspendedBy: self::viewerIsStaff() && $server->isSuspended() && $server->relationLoaded('suspendedBy')
                ? $server->suspendedBy?->name
                : new Optional,
            image: Lazy::whenLoaded(
                'imageDefinition',
                $server,
                fn (): ?ServerImageData => $server->imageDefinition ? ServerImageData::fromModel($server->imageDefinition) : null,
            ),
            address: Lazy::whenLoaded(
                'addresses',
                $server,
                fn () => app(ConnectAddressService::class)->for($server),
            ),
            waitsToMoveTo: self::viewerIsStaff() && $server->relationLoaded('queuedMigration')
                ? self::waitsToMoveTo($server)
                : new Optional,
            addressChange: $server->address_change,
            diskSizes: Lazy::whenLoaded(
                'disks',
                $server,
                fn () => $server->disks->sortBy('disk_index')->sortByDesc('is_primary')->pluck('size')->all(),
            ),
            addresses: Lazy::when(
                fn (): bool => self::viewerIsStaff() && $server->relationLoaded('addresses'),
                fn () => ConnectAddressData::collect(
                    app(ConnectAddressService::class)->all($server),
                    DataCollection::class,
                ),
            ),
        );

        // Enough to say which server something belongs to.
        return Viewer::isStaffWithout(AdminPermission::SERVERS_READ) ? $data->only('id', 'uuid', 'name') : $data;
    }

    /** Whether the caller is an application token, which acts as the panel itself. */
    private static function viewerIsSystem(): bool
    {
        /** @var User|SystemActor|null $actor */
        $actor = Auth::user();

        return $actor instanceof SystemActor;
    }

    private static function viewer(): ?User
    {
        return Auth::user() instanceof User ? Auth::user() : null;
    }

    /**
     * Fields the customer has no business seeing are gated on staff, not on ownership. An
     * application token is staff: it is the panel's own credential, minted by an administrator.
     */
    /**
     * A failed migration is for an admin to look at, and leaves the server
     * working where it was. In the client area it is a server like any other.
     */
    private static function lifecycleFor(Server $server): ServerLifecycle
    {
        return $server->lifecycle === ServerLifecycle::MIGRATION_FAILED && Area::of(request()) === Area::CLIENT
            ? ServerLifecycle::READY
            : $server->lifecycle;
    }

    private static function waitsToMoveTo(Server $server): ?string
    {
        $queued = $server->queuedMigration;

        return $queued === null || $queued->deployment_id !== null ? null : $queued->node->display_name;
    }

    private static function viewerIsStaff(): bool
    {
        return Viewer::isStaff();
    }

    /**
     * @return list<ServerPermission>
     */
    private static function permissionsFor(Server $server, ?User $viewer): array
    {
        if (self::viewerIsSystem()) {
            return ServerPermission::cases();
        }

        if ($viewer === null) {
            return [];
        }

        // The owner and an operator both act without a stored grant, so they are handed the whole
        // catalog rather than a subset the frontend would then have to special-case.
        if ($viewer->id === $server->user_id || $viewer->isAdmin()) {
            return ServerPermission::cases();
        }

        return $server->subuserFor($viewer)?->grantedPermissions() ?? [];
    }
}
