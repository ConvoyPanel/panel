<?php

namespace App\Services\Nodes;

use App\Data\Admin\Overview\MissedStartData;
use App\Data\Admin\Overview\NodeMissedStartsData;
use App\Data\Cluster\NodeResourceData;
use App\Data\Cluster\ServerResourceData;
use App\Data\Server\Proxmox\Activity\TaskData;
use App\Data\Server\ServerImageData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\MissedStartCause;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Facades\Audit;
use App\Models\MissedStart;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\SystemActor;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\DataCollection;

/**
 * Finds the servers that ran before their node restarted and are off since.
 *
 * Proxmox starts the ones with "Start on boot" one after another, and gives up on any that it
 * can't start then, such as one whose storage isn't up yet. Nothing tries again, and in the panel
 * such a server looks like one that somebody turned off. Convoy doesn't start them either: an
 * administrator does, on the dashboard.
 */
class MissedStartService
{
    /** Two readings of when a node booted are never exactly the same. */
    private const BOOT_TOLERANCE_SECONDS = 120;

    /** How long a server that went off is kept in mind, for a node that takes long to shut down. */
    private const REMEMBER_OFF_MINUTES = 60;

    /** How long to wait for a node that doesn't say whether it is done starting its servers. */
    private const SETTLE_MINUTES = 15;

    /** High availability starts its servers by itself, some minutes after the rest. */
    private const HA_SETTLE_MINUTES = 10;

    /** After this long, a server is off because nobody needs it. */
    private const KEEP_DAYS = 7;

    public function __construct(
        private ProxmoxActivityClient $activity,
        private ProxmoxConfigClient $config,
        private GuestStateCache $guestStates,
    ) {}

    /**
     * @param  Collection<int, ServerResourceData>  $guests  the guests the node's poll reported
     */
    public function handle(Node $node, ?NodeResourceData $resource, Collection $guests): void
    {
        // For the first seconds after a boot, Proxmox reports neither its uptime nor its guests.
        if ($resource === null || $resource->uptimeInSeconds <= 0) {
            return;
        }

        $guests = $guests
            ->filter(fn (ServerResourceData $guest): bool => $guest->nodeName === $node->name)
            ->keyBy('vmid');
        $bootedAt = now()->toImmutable()->subSeconds($resource->uptimeInSeconds);
        $hasRestarted = $node->booted_at !== null
            && $bootedAt->greaterThan($node->booted_at->toImmutable()->addSeconds(self::BOOT_TOLERANCE_SECONDS));
        $ran = $hasRestarted ? $this->ranBefore($node, $bootedAt) : [];
        $servers = $node->servers()->pluck('vmid', 'id')->all();

        DB::transaction(function () use ($node, $guests, $bootedAt, $hasRestarted, $ran, $servers) {
            if ($hasRestarted) {
                $this->expect($node, $bootedAt, array_values(array_intersect($ran, array_keys($servers))));
            }

            // Saved only when a server went on or off, so a quiet node isn't written to for this.
            $node->forceFill([
                'booted_at' => $hasRestarted || $node->booted_at === null ? $bootedAt : $node->booted_at,
                'running_servers' => $this->running($servers, $guests, $hasRestarted ? [] : $node->running_servers ?? []),
            ])->save();
        });

        $this->settle($node, $guests);
    }

    /**
     * What the dashboard lists, by node.
     *
     * @return DataCollection<int, NodeMissedStartsData>
     */
    public function list(): DataCollection
    {
        $missed = MissedStart::query()
            ->whereNotNull('settled_at')
            ->whereHas('server', $this->eligible(...))
            ->with(['node', 'server.user:id,name', 'server.imageDefinition.group'])
            ->get()
            // Down again: the node has a notice of its own, and nothing on it can be started.
            ->filter(fn (MissedStart $missed): bool => $missed->node->currentStatus() === NodeStatus::ONLINE
                && $missed->server->node_id === $missed->node_id
                // Started since the last poll.
                && ! $this->guestStates->stateFor($missed->server)?->isOn());

        return NodeMissedStartsData::collect(
            $missed
                ->groupBy('node_id')
                ->map(fn (Collection $group): NodeMissedStartsData => new NodeMissedStartsData(
                    nodeId: $group->first()->node_id,
                    nodeName: $group->first()->node->display_name,
                    restartedAt: $group->max('restarted_at')->toImmutable(),
                    servers: MissedStartData::collect($this->describe($group), DataCollection::class),
                ))
                ->sortBy('nodeName')
                ->values(),
            DataCollection::class,
        );
    }

    /**
     * The servers that ran when the node went down.
     *
     * One that shuts down in order stops its servers first, while it still answers. Those that
     * went off since it began count as well, and one that somebody turned off before doesn't.
     *
     * @return list<int>
     */
    private function ranBefore(Node $node, CarbonImmutable $bootedAt): array
    {
        $servers = $node->running_servers ?? [];

        if ($servers === []) {
            return [];
        }

        $stoppedAt = null;

        if (array_filter($servers) !== []) {
            $since = ($node->last_seen_at ?? $bootedAt)->toImmutable()->subMinutes(self::REMEMBER_OFF_MINUTES);

            $stoppedAt = $this->tasks($node, 'stopall', $since)
                ?->filter(fn (TaskData $task) => $task->startTime->lessThan($bootedAt))
                ->max(fn (TaskData $task) => $task->startTime->getTimestamp());
        }

        return array_keys(array_filter(
            $servers,
            fn (?int $offSince): bool => $offSince === null || ($stoppedAt !== null && $offSince >= $stoppedAt),
        ));
    }

    /** @param  list<int>  $serverIds */
    private function expect(Node $node, CarbonImmutable $bootedAt, array $serverIds): void
    {
        $now = now();

        MissedStart::query()->upsert(
            array_map(fn (int $id): array => [
                'server_id' => $id,
                'node_id' => $node->id,
                'restarted_at' => $bootedAt,
                'cause' => null,
                'error' => null,
                'settled_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $serverIds),
            ['server_id'],
            ['node_id', 'restarted_at', 'cause', 'error', 'settled_at', 'updated_at'],
        );
    }

    /**
     * The node's servers that run, by ID, and those that went off lately with when that was seen.
     *
     * @param  array<int, int>  $servers  VMID by server ID
     * @param  Collection<int, ServerResourceData>  $guests  by VMID
     * @param  array<int, ?int>  $before
     * @return array<int, ?int>
     */
    private function running(array $servers, Collection $guests, array $before): array
    {
        $forgetBefore = now()->subMinutes(self::REMEMBER_OFF_MINUTES)->getTimestamp();
        $running = [];

        foreach ($servers as $id => $vmid) {
            $isOn = $this->isOn($guests->get($vmid));

            if ($isOn === true) {
                $running[$id] = null;
            } elseif (array_key_exists($id, $before)) {
                // Not reported at all: as it was.
                $offSince = $isOn === null ? $before[$id] : $before[$id] ?? now()->getTimestamp();

                if ($offSince === null || $offSince >= $forgetBefore) {
                    $running[$id] = $offSince;
                }
            }
        }

        ksort($running);

        return $running;
    }

    /** @param  Collection<int, ServerResourceData>  $guests  by VMID */
    private function settle(Node $node, Collection $guests): void
    {
        $missed = MissedStart::query()
            ->whereHas('server', fn (Builder $servers) => $servers->where('node_id', $node->id))
            ->with('server')
            ->get();

        [$over, $off] = $missed->partition(fn (MissedStart $missed): bool => $this->isOn($guests->get($missed->server->vmid)) === true
            // Moved to this node since.
            || $missed->node_id !== $node->id
            // Off for a reason of its own, or without a VM to start.
            || ! $this->isEligible($missed->server)
            || $missed->restarted_at->lessThan(now()->subDays(self::KEEP_DAYS)));

        if ($over->isNotEmpty()) {
            MissedStart::query()->whereKey($over->modelKeys())->delete();
        }

        $open = $off->filter(fn (MissedStart $missed): bool => $missed->settled_at === null
            && $this->isOn($guests->get($missed->server->vmid)) === false
            && ! ($guests->get($missed->server->vmid)->haState !== null && $missed->restarted_at->greaterThan(now()->subMinutes(self::HA_SETTLE_MINUTES))));

        if ($open->isEmpty()) {
            return;
        }

        $restartedAt = $open->max('restarted_at')->toImmutable();

        if (! $this->isDoneStarting($node, $restartedAt)) {
            return;
        }

        $starts = $this->tasks($node, 'qmstart', $restartedAt)
            ?->sortBy(fn (TaskData $task) => $task->startTime->getTimestamp())
            ->keyBy('targetId');

        foreach ($open as $missedStart) {
            $this->settleOne($missedStart, $starts?->get((string) $missedStart->server->vmid));
        }
    }

    private function settleOne(MissedStart $missed, ?TaskData $start): void
    {
        // Somebody else is starting it right now.
        if ($start !== null && $start->endTime === null) {
            return;
        }

        $server = $missed->server;

        $error = is_string($start?->exitStatus) ? $start->exitStatus : null;
        $cause = match (true) {
            $error !== null && self::storageIn($error) !== null => MissedStartCause::STORAGE_OFFLINE,
            $error !== null => MissedStartCause::START_FAILED,
            // It did start, and went off again.
            $start !== null => MissedStartCause::UNKNOWN,
            $this->startsOnBoot($server) === false => MissedStartCause::START_ON_BOOT_OFF,
            default => MissedStartCause::UNKNOWN,
        };

        DB::transaction(function () use ($missed, $server, $cause, $error) {
            $missed->update(['cause' => $cause, 'error' => $error, 'settled_at' => now()]);

            Audit::record(
                AuditEvent::SERVER_START_MISSED,
                subject: $server,
                properties: ['cause' => $cause->value],
                actor: SystemActor::instance(),
            );
        });
    }

    /** Whether Proxmox has been through the servers it starts when it boots. */
    private function isDoneStarting(Node $node, CarbonImmutable $bootedAt): bool
    {
        // It is one task, which also runs, and ends at once, when there is nothing to start.
        $task = $this->tasks($node, 'startall', $bootedAt)
            ?->sortBy(fn (TaskData $task) => $task->startTime->getTimestamp())
            ->first();

        return $task === null
            ? $bootedAt->lessThan(now()->subMinutes(self::SETTLE_MINUTES))
            : $task->endTime !== null;
    }

    /** @return Collection<int, TaskData>|null null when the node doesn't say */
    private function tasks(Node $node, string $type, CarbonImmutable $since): ?Collection
    {
        try {
            return $this->activity->setNode($node)->getNodeTasks($type, $since);
        } catch (RequestException|ConnectionException) {
            return null;
        }
    }

    private function startsOnBoot(Server $server): ?bool
    {
        try {
            return (int) ($this->config->setServer($server)->getRawConfig()['onboot'] ?? 0) === 1;
        } catch (RequestException|ConnectionException|GuestIdentityException) {
            return null;
        }
    }

    /** Null when Proxmox doesn't know, which it says while the node is still coming up. */
    private function isOn(?ServerResourceData $guest): ?bool
    {
        return match ($guest?->status) {
            null, 'unknown' => null,
            PowerState::STOPPED->value => false,
            default => true,
        };
    }

    private function isEligible(Server $server): bool
    {
        return $server->lifecycle === ServerLifecycle::READY
            && $server->suspended_at === null
            && $server->flagged_at === null;
    }

    /**
     * The same in a query.
     *
     * @param  Builder<Server>  $servers
     * @return Builder<Server>
     */
    private function eligible(Builder $servers): Builder
    {
        return $servers
            ->where('lifecycle', ServerLifecycle::READY)
            ->whereNull('suspended_at')
            ->whereNull('flagged_at');
    }

    /**
     * @param  Collection<int, MissedStart>  $group
     * @return Collection<int, MissedStartData>
     */
    private function describe(Collection $group): Collection
    {
        $names = $group->map(fn (MissedStart $missed): ?string => self::storageIn($missed->error))->filter()->unique();
        $displayNames = $names->isEmpty() ? collect() : $group->first()->node->storages()
            ->whereIn('storages.name', $names)
            ->get()
            ->mapWithKeys(fn (Storage $storage): array => [$storage->name => $storage->display_name ?? $storage->name]);

        return $group
            ->map(function (MissedStart $missed) use ($displayNames) {
                $storage = self::storageIn($missed->error);

                return new MissedStartData(
                    id: $missed->server->id,
                    uuid: $missed->server->uuid,
                    name: $missed->server->name,
                    ownerName: $missed->server->user->name,
                    image: $missed->server->imageDefinition === null ? null : ServerImageData::fromModel($missed->server->imageDefinition),
                    cause: $missed->cause ?? MissedStartCause::UNKNOWN,
                    storage: $storage === null ? null : $displayNames->get($storage, $storage),
                    error: $missed->error,
                );
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * The storage a failed start was about: "storage 'nas' is not online", or "unable to activate
     * storage 'nas' - directory '/mnt/pve/nas' does not exist or is unreachable".
     */
    private static function storageIn(?string $error): ?string
    {
        return preg_match("/unable to activate storage '([^']+)'|storage '([^']+)' is not (?:online|available|active)/i", $error ?? '', $matches) === 1
            ? ($matches[1] ?: $matches[2])
            : null;
    }
}
