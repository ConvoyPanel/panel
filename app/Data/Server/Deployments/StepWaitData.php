<?php

namespace App\Data\Server\Deployments;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Models\DeploymentStep;
use App\Models\Node;
use App\Models\ServerMigrationTransfer;
use App\Services\Servers\MigrationLeftoverService;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/** A step that can't go on because a node isn't answering. */
class StepWaitData extends Data
{
    /** The steps of a migration after which giving up doesn't undo it. */
    private const FORWARD_ONLY = ['destroy-source', 'rebind-network', 'start-vm'];

    public function __construct(
        public CarbonImmutable $since,
        /** Staff only, and null when it isn't known which one it is. */
        public ?string $node,
        /** After how many minutes the migration is undone. Null if it won't be. */
        public ?int $undoneAfterMinutes,
    ) {}

    public static function fromStep(DeploymentStep $step, bool $namesNode): ?self
    {
        $wait = $step->status === DeploymentStatus::RUNNING ? GiveUpOnFailure::waiting($step) : null;

        if ($wait === null) {
            return null;
        }

        return new self(
            since: $wait['since'],
            node: $namesNode ? self::downNode($step)?->display_name : null,
            undoneAfterMinutes: self::isUndoable($step) ? $wait['minutes'] : null,
        );
    }

    /**
     * Proxmox carries on with its own move while the panel can't see it, so a
     * step that waits for that one isn't undone either.
     */
    private static function isUndoable(DeploymentStep $step): bool
    {
        return $step->deployment->type === DeploymentType::MIGRATE
            && ! in_array($step->name, self::FORWARD_ONLY, true)
            && ! ($step->name === 'migrate-vm' && $step->task_upid !== null);
    }

    private static function downNode(DeploymentStep $step): ?Node
    {
        $server = $step->deployment->server;
        $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $step->deployment_id);

        return collect([$transfer?->sourceNode, $transfer?->destinationNode, $server->node])
            // A deletion also needs the node that has the VM of a server that couldn't be switched over.
            ->merge($step->deployment->type === DeploymentType::DELETE ? app(MigrationLeftoverService::class)->neededNodes($server) : [])
            ->filter()
            ->first(fn (Node $node): bool => SkipIfNodeIsDown::isDown($node));
    }
}
