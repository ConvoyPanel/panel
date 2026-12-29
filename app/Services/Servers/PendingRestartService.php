<?php

namespace App\Services\Servers;

use App\Data\Server\Proxmox\ServerStateData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\PendingChange;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Proxmox\RequestException;
use App\Facades\Audit;
use App\Jobs\Server\CheckPendingChangesJob;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxCloudinitClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Support\Jobs\JobQueue;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Keeps the list of what was changed on a running server and waits for a restart.
 *
 * Nothing here can fail the change it is about: when the node doesn't answer, the list is only
 * incomplete.
 *
 * @phpstan-type Entry array{change: string, changed_at: string, from: mixed}
 */
class PendingRestartService
{
    /** At most this often, in seconds, a server somebody looks at is asked when it last booted. */
    private const GUEST_CHECK_INTERVAL = 30;

    public function __construct(
        private ProxmoxServerClient $serverClient,
        private ProxmoxConfigClient $configClient,
        private ProxmoxCloudinitClient $cloudinitClient,
        private GuestUptimeService $guestUptime,
    ) {}

    /**
     * After a change to what cloud-init gives the guest. The drive is made again right away, or a
     * restart from inside the guest would still read the old one.
     *
     * @param  mixed  $from  What it was. A change back to it leaves nothing to wait for. Null when
     *                       that can't be told, such as for a password.
     */
    public function cloudinitChanged(Server $server, PendingChange $change, mixed $from = null, mixed $to = null): void
    {
        // A build starts its guest at the end, with everything in place.
        if ($server->lifecycle !== ServerLifecycle::READY) {
            return;
        }

        $this->regenerateDrive($server);

        if ($this->isRunning($server)) {
            $this->add($server, $change, $from, $to);
        }
    }

    /**
     * After a change to the VM itself. Proxmox knows which of them it couldn't make while the VM
     * runs.
     */
    public function hardwareChanged(Server $server): void
    {
        if ($server->lifecycle !== ServerLifecycle::READY) {
            return;
        }

        try {
            $rows = $this->configClient->setServer($server)->getPendingConfig();
        } catch (RequestException|ConnectionException) {
            return;
        }

        $waiting = collect($rows)
            // A row without `pending` is a setting as it is. `delete` is one that goes away.
            ->filter(fn (array $row): bool => array_key_exists('pending', $row) || ! empty($row['delete']))
            ->map(fn (array $row) => PendingChange::fromConfigKey((string) ($row['key'] ?? '')))
            ->filter()
            ->unique();

        $this->write($server, fn (Collection $entries) => $entries
            ->filter(fn (array $entry): bool => PendingChange::from($entry['change'])->isAppliedByGuest()
                || $waiting->contains(PendingChange::from($entry['change'])))
            ->concat($waiting
                ->reject(fn (PendingChange $change) => $entries->contains('change', $change->value))
                ->map(fn (PendingChange $change): array => $this->entry($change))));
    }

    /**
     * What the running guest still has of it, and since when it waits. Null when it doesn't.
     *
     * @return Entry|null
     */
    public function find(Server $server, PendingChange $change): ?array
    {
        return collect($server->pending_changes)->firstWhere('change', $change->value);
    }

    /** The guest has it already, such as a password set through its agent. */
    public function applied(Server $server, PendingChange $change): void
    {
        if ($server->pending_changes !== null) {
            $this->write($server, fn (Collection $entries) => $entries->where('change', '!=', $change->value));
        }
    }

    /**
     * Takes off what a restart has applied, from a reading of the VM's state.
     */
    public function observe(Server $server, ServerStateData $state): void
    {
        if ($server->pending_changes === null) {
            return;
        }

        // It starts with everything.
        if ($state->powerState === PowerState::STOPPED) {
            $this->write($server, fn (): Collection => new Collection);

            return;
        }

        $startedAt = CarbonImmutable::now()->subSeconds($state->uptime);
        $applied = collect($server->pending_changes)
            ->filter(fn (array $entry) => $startedAt->isAfter($entry['changed_at']))
            ->map(fn (array $entry) => PendingChange::from($entry['change']));

        // A VM that moved to another node counts as started there, and still has its old hardware.
        if ($applied->contains(fn (PendingChange $change): bool => ! $change->isAppliedByGuest())) {
            $this->hardwareChanged($server);
        }

        $this->bootedAt($server, $startedAt);

        if ($this->waitsForGuest($server)
            && Cache::add("servers:{$server->id}:pending-changes-check", true, self::GUEST_CHECK_INTERVAL)) {
            CheckPendingChangesJob::dispatch($server)->onQueue(JobQueue::SYNC);
        }
    }

    /**
     * Asks the guest when it booted, which Proxmox can't tell: a restart from inside the guest
     * leaves the VM running.
     */
    public function checkGuest(Server $server): void
    {
        if (! $this->waitsForGuest($server)) {
            return;
        }

        $uptime = $this->guestUptime->seconds($server);

        if ($uptime !== null) {
            $this->bootedAt($server, CarbonImmutable::now()->subSeconds($uptime));
        } elseif ($this->hasNewHostname($server)) {
            $this->applied($server, PendingChange::HOSTNAME);
        }
    }

    /**
     * Makes the cloud-init drive again from the current config. A failure only delays the change
     * to the next start of the VM, when Proxmox does it anyway.
     */
    public function regenerateDrive(Server $server): void
    {
        try {
            $this->cloudinitClient->setServer($server)->regenerate();
        } catch (RequestException|ConnectionException $e) {
            Log::warning('Could not rebuild the cloud-init drive after a change; it is rebuilt at the next start.', [
                'server_id' => $server->id,
                'message' => $e instanceof RequestException ? $e->reason() : $e->getMessage(),
            ]);
        }
    }

    private function bootedAt(Server $server, CarbonImmutable $bootedAt): void
    {
        $isApplied = fn (array $entry): bool => PendingChange::from($entry['change'])->isAppliedByGuest()
            && $bootedAt->isAfter($entry['changed_at']);

        if (collect($server->pending_changes)->contains($isApplied)) {
            $this->write($server, fn (Collection $entries) => $entries->reject($isApplied));
        }
    }

    private function waitsForGuest(Server $server): bool
    {
        return collect($server->pending_changes)
            ->contains(fn (array $entry) => PendingChange::from($entry['change'])->isAppliedByGuest());
    }

    /**
     * Whether the guest already calls itself what it was renamed to. It may say the name with its
     * domain or without, so one of which only the domain changed has to match as a whole.
     */
    private function hasNewHostname(Server $server): bool
    {
        $entry = collect($server->pending_changes)->firstWhere('change', PendingChange::HOSTNAME->value);
        $name = $entry === null ? null : $this->guestUptime->hostname($server);

        if ($name === null) {
            return false;
        }

        $host = fn (?string $name) => Str::lower(Str::before((string) $name, '.'));

        return Str::lower($name) === Str::lower($server->hostname)
            || ($host($name) === $host($server->hostname) && $host($name) !== $host($entry['from']));
    }

    private function isRunning(Server $server): bool
    {
        try {
            return $this->serverClient->setServer($server)->getState()->powerState !== PowerState::STOPPED;
        } catch (RequestException|ConnectionException) {
            return false;
        }
    }

    private function add(Server $server, PendingChange $change, mixed $from, mixed $to): void
    {
        $this->write($server, function (Collection $entries) use ($change, $from, $to) {
            $earlier = $entries->firstWhere('change', $change->value);
            // What the running guest has is what it was before the first change.
            $from = $earlier === null ? $from : $earlier['from'];
            $rest = $entries->where('change', '!=', $change->value);

            return $from !== null && $from === $to ? $rest : $rest->push($this->entry($change, $from));
        });
    }

    /** @return Entry */
    private function entry(PendingChange $change, mixed $from = null): array
    {
        return [
            'change' => $change->value,
            'changed_at' => CarbonImmutable::now()->toJSON(),
            'from' => $from,
        ];
    }

    /** @param  callable(Collection<int, Entry>): Collection<int, Entry>  $change */
    private function write(Server $server, callable $change): void
    {
        DB::transaction(function () use ($server, $change) {
            /** @var Collection<int, Entry> $before */
            $before = collect(Server::query()->lockForUpdate()->findOrFail($server->id)->pending_changes);
            $after = $change($before)->values();

            $server->forceFill(['pending_changes' => $after->isEmpty() ? null : $after->all()]);

            if ($after->all() === $before->all()) {
                $server->syncOriginalAttribute('pending_changes');

                return;
            }

            $server->newQuery()->whereKey($server->id)->update([
                'pending_changes' => $server->getAttributes()['pending_changes'],
            ]);
            $server->syncOriginalAttribute('pending_changes');

            if ($after->pluck('change')->diff($before->pluck('change'))->isNotEmpty()) {
                Audit::record(
                    AuditEvent::SERVER_RESTART_PENDING,
                    subject: $server,
                    properties: ['changes' => $after->pluck('change')->all()],
                );
            }
        });
    }
}
