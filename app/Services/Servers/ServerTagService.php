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
use App\Models\FirewallPolicy;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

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
            $server->update(['tags' => $tags]);

            Audit::record(
                AuditEvent::ADMIN_SERVER_TAGS_UPDATED,
                subject: $server,
                properties: array_filter(['added' => $added, 'removed' => $removed]),
            );
        });

        if ($server->lifecycle !== ServerLifecycle::DELETING) {
            SyncServerProxmoxTagsJob::dispatch($server->id)->afterCommit();

            if (FirewallPolicy::query()->whereRaw('jsonb_array_length(server_tags) > 0')->exists()) {
                SyncServerFirewallPoliciesJob::dispatch($server->id)->afterCommit();
            }
        }

        return true;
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
                        fn (string $tag) => in_array($tag, $placed, true) || ! in_array($tag, $current, true),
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

            return;
        }

        if ($ours !== $placed) {
            $server->forceFill(['proxmox_tags' => $ours])->save();
        }
    }

    /** @return list<string> */
    private static function parse(?string $tags): array
    {
        return preg_split('/[;,\s]+/', $tags ?? '', flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
