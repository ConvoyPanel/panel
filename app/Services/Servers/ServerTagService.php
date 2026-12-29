<?php

namespace App\Services\Servers;

use App\Data\Server\Proxmox\Config\ServerConfigData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Server\ConfigModifiedException;
use App\Exceptions\Proxmox\RequestException;
use App\Facades\Audit;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Jobs\Server\SyncServerProxmoxTagsJob;
use App\Models\AuditLog;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Support\NodeTags;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * A server's tags: which policies cover it, and a label for admins.
 *
 * They are copied to the guest's tags in Proxmox, one way. Tags somebody added
 * there stay, and never change what Convoy thinks the server carries.
 */
class ServerTagService
{
    public function __construct(
        private ConnectionInterface $connection,
        private ProxmoxConfigClient $configClient,
    ) {}

    /**
     * Saves the server's tags, and queues what follows from them: its firewall
     * policies and its tags in Proxmox.
     *
     * @param  list<string>  $tags  normalized
     * @return bool false when the server already had exactly these
     */
    public function set(Server $server, array $tags): bool
    {
        $before = $server->tags;
        $added = array_values(array_diff($tags, $before));
        $removed = array_values(array_diff($before, $tags));

        if ($added === [] && $removed === []) {
            return false;
        }

        $this->connection->transaction(function () use ($server, $tags, $added, $removed) {
            $server->forceFill(['tags' => $tags, 'proxmox_tags_pending' => true])->save();

            Audit::record(
                AuditEvent::ADMIN_SERVER_TAGS_UPDATED,
                subject: $server,
                properties: array_filter(['added' => $added, 'removed' => $removed]),
            );
        });

        $this->queueSync(collect([$server]));

        return true;
    }

    /**
     * Adds tags to several servers and takes others off, in one go. What each
     * server has is read under a lock, so two of these at once both count.
     *
     * @param  list<string>  $uuids
     * @param  list<string>  $add  normalized
     * @param  list<string>  $remove  normalized
     *
     * @throws ValidationException
     */
    public function change(array $uuids, array $add, array $remove): void
    {
        $this->connection->transaction(function () use ($uuids, $add, $remove) {
            $servers = Server::query()->whereIn('uuid', $uuids)->orderBy('id')->lockForUpdate()->get();

            if ($servers->count() !== count($uuids)) {
                throw ValidationException::withMessages(['servers' => __("One of these servers doesn't exist anymore.")]);
            }

            $before = $servers->pluck('tags', 'id');
            $after = $before->map(fn (array $tags) => NodeTags::normalize([...array_diff($tags, $remove), ...$add]));
            $changed = $servers->filter(fn (Server $server): bool => array_diff($after[$server->id], $before[$server->id]) !== []
                || array_diff($before[$server->id], $after[$server->id]) !== []);

            $full = $servers->first(fn (Server $server): bool => count($after[$server->id]) > NodeTags::MAX_COUNT);

            if ($full !== null) {
                throw ValidationException::withMessages(['add' => __(':name would have more than :max tags.', [
                    'name' => $full->name,
                    'max' => NodeTags::MAX_COUNT,
                ])]);
            }

            // Most of them end up with one of a few lists, and each list is one update.
            $changed->groupBy(fn (Server $server): string|false => json_encode($after[$server->id]))->each(
                fn (Collection $group, string $tags) => Server::query()
                    ->whereKey($group->pluck('id'))
                    ->update(['tags' => $tags, 'proxmox_tags_pending' => true]),
            );

            Audit::recordMany(AuditEvent::ADMIN_SERVER_TAGS_UPDATED, $changed->toBase()->map(fn (Server $server): array => [
                'subject' => $server,
                'properties' => array_filter([
                    'added' => array_values(array_diff($after[$server->id], $before[$server->id])),
                    'removed' => array_values(array_diff($before[$server->id], $after[$server->id])),
                ]),
            ])->values());

            $this->queueSync($changed);
        });
    }

    /**
     * Copies the tags of the servers on a node that couldn't be written before.
     */
    public function retryPending(Node $node): void
    {
        $node->servers()
            ->where('proxmox_tags_pending', true)
            ->get()
            ->filter(fn (Server $server): bool => $server->hasGuest())
            ->each(fn (Server $server) => SyncServerProxmoxTagsJob::dispatch($server->id));
    }

    /**
     * After a restore the guest has the tags it had at the time of the backup,
     * with some Convoy put there and took off since. Counts every tag the
     * server ever had here as Convoy's, so the next copy takes those off again.
     */
    public function reclaimTags(Server $server): void
    {
        $ever = AuditLog::query()
            ->forEvent(AuditEvent::ADMIN_SERVER_TAGS_UPDATED)
            ->forSubject($server)
            ->get()
            ->flatMap(fn (AuditLog $log): array => [
                ...(array) $log->properties->get('added', []),
                ...(array) $log->properties->get('removed', []),
            ]);

        $server->forceFill([
            'proxmox_tags' => $ever->merge($server->proxmox_tags)->merge($server->tags)->unique()->values()->all(),
        ])->save();
    }

    /**
     * @param  Collection<int, Server>  $servers
     */
    private function queueSync(Collection $servers): void
    {
        $hasPolicies = FirewallPolicy::query()->whereRaw('jsonb_array_length(server_tags) > 0')->exists();

        foreach ($servers as $server) {
            // One without a guest gets both when it is built.
            if ($server->lifecycle === ServerLifecycle::DELETING || ! $server->hasGuest()) {
                continue;
            }

            SyncServerProxmoxTagsJob::dispatch($server->id)->afterCommit();

            if ($hasPolicies) {
                SyncServerFirewallPoliciesJob::dispatch($server->id)->afterCommit();
            }
        }
    }

    /**
     * Puts the server's tags on its guest in Proxmox and takes off the ones
     * Convoy put there that it no longer has.
     *
     * Proxmox can be set to allow only registered tags, or to let nobody but
     * its admins add new ones. The tags still work in Convoy then, so a refusal
     * is logged rather than thrown.
     *
     * @throws RequestException
     * @throws ConfigModifiedException
     * @throws ConnectionException
     */
    public function syncToProxmox(Server $server): void
    {
        $tags = $server->tags;
        $placed = $server->proxmox_tags;

        if ($tags === [] && $placed === []) {
            $this->copied($server);

            return;
        }

        $ours = [];

        try {
            $this->configClient->setServer($server)->modify(
                function (ServerConfigData $config) use ($tags, $placed, &$ours) {
                    $current = self::parse($config->tags);
                    $kept = array_diff($current, array_diff($placed, $tags));
                    $wanted = array_values(array_unique([...$kept, ...$tags]));

                    // One that was already there and isn't ours stays somebody else's.
                    $ours = array_values(array_filter(
                        $tags,
                        fn (string $tag): bool => in_array($tag, $placed, true) || ! in_array($tag, $current, true),
                    ));

                    return match (true) {
                        array_diff($wanted, $current) === [] && array_diff($current, $wanted) === [] => [],
                        $wanted === [] => ['delete' => 'tags'],
                        default => ['tags' => implode(';', $wanted)],
                    };
                },
            );
        } catch (RequestException $e) {
            if (! in_array($e->response->status(), [400, 403], true)) {
                throw $e;
            }

            Log::warning("Proxmox refused the tags of server {$server->id}", ['error' => $e->getMessage()]);
            $this->copied($server);

            return;
        }

        if ($ours !== $placed) {
            $server->forceFill(['proxmox_tags' => $ours])->save();
        }

        $this->copied($server);
    }

    /** Nothing is left to copy, unless the tags changed while this ran. */
    private function copied(Server $server): void
    {
        Server::query()
            ->whereKey($server->id)
            ->where('proxmox_tags_pending', true)
            ->whereRaw('tags = ?::jsonb', [json_encode($server->tags)])
            ->update(['proxmox_tags_pending' => false]);
    }

    /**
     * The tags of a guest's config that a server can have too. Proxmox also
     * allows characters that Convoy's tags don't have.
     *
     * @return list<string>
     */
    public static function usableTags(?string $tags): array
    {
        return array_slice(array_values(array_filter(
            NodeTags::normalize(self::parse($tags)),
            fn (string $tag): bool => preg_match('/^[a-z0-9][a-z0-9-]*$/', $tag) === 1 && strlen($tag) <= NodeTags::MAX_LENGTH,
        )), 0, NodeTags::MAX_COUNT);
    }

    /** @return list<string> */
    private static function parse(?string $tags): array
    {
        return preg_split('/[;,\s]+/', $tags ?? '', flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
