<?php

namespace App\Services\Nodes;

use App\Exceptions\Http\Node\NodeChangesPausedException;
use App\Http\Middleware\RefuseWhileNodeChangesPaused;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Jobs\Server\FinishGuestImportJob;
use App\Models\Node;
use App\Models\Server;
use App\Services\Servers\ServerTagService;
use App\Support\Anchor\AnchorConsoleProtocol;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

/**
 * Keeps the panel from changing anything on a node until an admin says it may.
 *
 * `convoy restore` turns it on in the backup it puts in place. What the panel
 * knows is then older than what the nodes have, and a job that went by it
 * would stop, move or delete the wrong servers. Reading goes on, because the
 * status polls are what finds the differences.
 *
 * Checked in four places:
 *  - requests that change a server: {@see RefuseWhileNodeChangesPaused}
 *  - scheduled commands: `routes/console.php`
 *  - jobs that something else than a request queues: {@see SkipWhileNodeChangesPaused}
 *  - every call to a node, for whatever got past those: {@see self::middleware()}
 *
 * One row in the settings table, written by the `convoy` script before the panel starts, so its
 * name and format can't change without that script.
 */
class NodeChangePause
{
    public const GROUP = 'install';

    public const NAME = 'node_changes_paused';

    /** Calls that change nothing on the node, though they aren't a GET. */
    private const HARMLESS_PATHS = [
        AnchorProtocol::CHECK_IN,
        AnchorConsoleProtocol::CLOSE,
        '/agent/ping',
    ];

    /** @var array{since: string, backup_made_at?: string|null, imports?: array<int, list<string>>}|null */
    private ?array $state = null;

    private bool $isRead = false;

    public function isActive(): bool
    {
        return $this->state() !== null;
    }

    public function since(): ?CarbonImmutable
    {
        return $this->time('since');
    }

    /** When the backup was made that the panel goes by now. */
    public function backupMadeAt(): ?CarbonImmutable
    {
        return $this->time('backup_made_at');
    }

    /**
     * @throws NodeChangesPausedException
     */
    public function assertInactive(): void
    {
        if ($this->isActive()) {
            throw new NodeChangesPausedException;
        }
    }

    /** What `convoy restore` does in SQL. */
    public function begin(?CarbonImmutable $backupMadeAt = null): void
    {
        $this->write([
            'since' => now()->toIso8601ZuluString(),
            'backup_made_at' => $backupMadeAt?->toIso8601ZuluString(),
        ]);
    }

    /**
     * An import made during the pause is finished on the node when it ends.
     *
     * @param  list<string>  $removedInterfaces
     */
    public function deferImport(Server $server, array $removedInterfaces): void
    {
        DB::transaction(function () use ($server, $removedInterfaces) {
            // Two imports at once may not lose one.
            $this->query()->lockForUpdate()->first();
            $this->isRead = false;

            if (($state = $this->state()) !== null) {
                $state['imports'][$server->id] = $removedInterfaces;
                $this->write($state);
            }
        });
    }

    /** Lets the panel change nodes again, and sends them what was held back. */
    public function end(): void
    {
        $imports = $this->state()['imports'] ?? [];

        $this->query()->delete();
        $this->state = null;
        $this->isRead = true;

        foreach (Server::query()->findMany(array_keys($imports)) as $server) {
            FinishGuestImportJob::dispatch($server, $imports[$server->id]);
        }

        // The scheduler does the same within a quarter of an hour. This is so that what an admin
        // sees right after pressing Continue is how it stays.
        foreach (Node::query()->get() as $node) {
            SyncPortForwardsJob::dispatch($node->id);
            ReconcileFirewallPoliciesJob::dispatch($node->id);
            ReconcileNodeAccessJob::dispatch($node->id);
            app(ServerTagService::class)->retryPending($node);
        }
    }

    /**
     * Guzzle middleware for a node's client: refuses every call that changes something.
     *
     * @return Closure(callable): Closure
     */
    public function middleware(): Closure
    {
        return fn (callable $handler): Closure => fn (RequestInterface $request, array $options): PromiseInterface => $this->refuses($request)
            ? Create::rejectionFor(new NodeChangesPausedException)
            : $handler($request, $options);
    }

    private function refuses(RequestInterface $request): bool
    {
        return ! in_array($request->getMethod(), ['GET', 'HEAD'], true)
            && ! Str::endsWith($request->getUri()->getPath(), self::HARMLESS_PATHS)
            && $this->isActive();
    }

    private function time(string $key): ?CarbonImmutable
    {
        $value = $this->state()[$key] ?? null;

        return $value === null ? null : CarbonImmutable::parse($value);
    }

    /** @return array{since: string, backup_made_at?: string|null, imports?: array<int, list<string>>}|null */
    private function state(): ?array
    {
        if (! $this->isRead) {
            $payload = $this->query()->value('payload');

            $this->state = $payload === null ? null : json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $this->isRead = true;
        }

        return $this->state;
    }

    /** @param  array<string, mixed>  $state */
    private function write(array $state): void
    {
        DB::table('settings')->updateOrInsert(
            ['group' => self::GROUP, 'name' => self::NAME],
            ['locked' => false, 'payload' => json_encode($state), 'created_at' => now(), 'updated_at' => now()],
        );

        $this->state = $state;
        $this->isRead = true;
    }

    private function query()
    {
        return DB::table('settings')->where('group', self::GROUP)->where('name', self::NAME);
    }
}
