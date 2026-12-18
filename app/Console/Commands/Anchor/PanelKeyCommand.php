<?php

namespace App\Console\Commands\Anchor;

use App\Enums\Anchor\PanelKeyStatus;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\Node;
use App\Models\Relay;
use App\Models\SystemActor;
use App\Services\Anchor\PanelIdentity;
use App\Services\Anchor\PanelKeyInstallations;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Shows and changes the panel's identity key: `convoy panel-key`.
 *
 * Run over SSH on the panel's host, this is where an admin reads the key the
 * enrollment commands pin without trusting a browser that may have clicked
 * through a certificate warning.
 */
class PanelKeyCommand extends Command
{
    protected $description = "Show the panel's identity key, or rotate or replace it.";

    protected $signature = 'anchor:panel-key
        {action? : rotate, retire or replace. Omit to show the key}
        {--force : Retire or replace the key even though installations still use it}
        {--fingerprint : Print only the fingerprint, for scripts}';

    protected $help = <<<'TEXT'
        rotate   creates a new key. Each node and relay moves to it on its next heartbeat, and new
                 enrollment commands carry it.
        retire   finishes a rotation once every installation has moved, and deletes the old key.
        replace  creates a new key the old one doesn't vouch for, for when the old one may have
                 leaked. Every node and relay then has to enroll again or pin the new key.

        Examples:
          convoy panel-key
          convoy panel-key rotate
          convoy panel-key retire
        TEXT;

    public function handle(PanelIdentity $identity, PanelKeyInstallations $installations): int
    {
        if ($this->option('fingerprint')) {
            $this->line($identity->fingerprint());

            return self::SUCCESS;
        }

        return match ($this->argument('action')) {
            null => $this->show($identity, $installations),
            'rotate' => $this->rotate($identity),
            'retire' => $this->retire($identity, $installations),
            'replace' => $this->replace($identity, $installations),
            default => $this->unknown(),
        };
    }

    private function unknown(): int
    {
        $this->components->error("{$this->argument('action')} isn't an action. Use rotate, retire or replace, or none to show the key.");

        return self::FAILURE;
    }

    private function show(PanelIdentity $identity, PanelKeyInstallations $installations): int
    {
        $this->line("Fingerprint  {$identity->fingerprint()}");

        if ($identity->rotating()) {
            $waiting = $installations->withStatus(PanelKeyStatus::PREVIOUS);
            $this->line("Old key      {$identity->current()->fingerprint()}");
            $this->newLine();
            $this->line($waiting->isEmpty()
                ? "Every installation has moved to the new key. Run 'convoy panel-key retire' to finish the rotation."
                : "Still on the old key: {$installations->names($waiting)}.");
        }

        $this->newLine();
        $this->line('Enrollment commands pin this key. To pin it on a node or relay that is already enrolled, run this there as root:');
        $this->line("  {$identity->pinCommand()}");

        return self::SUCCESS;
    }

    private function rotate(PanelIdentity $identity): int
    {
        $old = $identity->current();

        try {
            $new = $identity->rotate();
        } catch (RuntimeException) {
            $this->components->error("A rotation is already in progress. Run 'convoy panel-key retire' to finish it.");

            return self::FAILURE;
        }

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_PANEL_KEY_ROTATED,
            properties: ['fingerprint' => $new->fingerprint(), 'previous' => $old->fingerprint(), 'via' => 'cli'],
            actor: SystemActor::instance(),
        );

        $this->components->info('Started a rotation to a new panel key.');
        $this->line("New key  {$new->fingerprint()}");
        $this->newLine();
        $this->line("New enrollment commands carry the new key. Each node and relay moves to it on its next heartbeat. Run 'convoy panel-key' to see which haven't, and 'convoy panel-key retire' once all have.");

        return self::SUCCESS;
    }

    private function retire(PanelIdentity $identity, PanelKeyInstallations $installations): int
    {
        if (! $identity->rotating()) {
            $this->components->error("There's no rotation to finish. Run 'convoy panel-key rotate' to start one.");

            return self::FAILURE;
        }

        $waiting = $installations->withStatus(PanelKeyStatus::PREVIOUS);

        if ($waiting->isNotEmpty() && ! $this->option('force')) {
            $this->components->error("These are still on the old key: {$installations->names($waiting)}. Wait for their next heartbeat, or run 'convoy panel-key retire --force' and enroll them again.");

            return self::FAILURE;
        }

        $current = $identity->retire();

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_PANEL_KEY_RETIRED,
            properties: ['fingerprint' => $current->fingerprint(), 'cut_off' => $waiting->count(), 'via' => 'cli'],
            actor: SystemActor::instance(),
        );

        $this->components->info("Retired the old panel key. The panel's key is now {$current->fingerprint()}.");
        $this->cutOff($waiting, $installations, $identity);

        return self::SUCCESS;
    }

    private function replace(PanelIdentity $identity, PanelKeyInstallations $installations): int
    {
        $pinned = $installations->withStatus(PanelKeyStatus::PINNED, PanelKeyStatus::PREVIOUS);

        if ($pinned->isNotEmpty() && ! $this->option('force')) {
            $this->components->error("These have the current key pinned and stop accepting the panel's replies once it's replaced: {$installations->names($pinned)}. Run 'convoy panel-key replace --force' to replace it anyway, then enroll each again or pin the new key on it.");

            return self::FAILURE;
        }

        $old = $identity->current();
        $new = $identity->replace();

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_PANEL_KEY_REPLACED,
            properties: ['fingerprint' => $new->fingerprint(), 'previous' => $old->fingerprint(), 'cut_off' => $pinned->count(), 'via' => 'cli'],
            actor: SystemActor::instance(),
        );

        $this->components->info("Replaced the panel key. The new key is {$new->fingerprint()}.");
        $this->cutOff($pinned, $installations, $identity);

        return self::SUCCESS;
    }

    /** @param  Collection<int, Node|Relay>  $cutOff */
    private function cutOff(Collection $cutOff, PanelKeyInstallations $installations, PanelIdentity $identity): void
    {
        if ($cutOff->isEmpty()) {
            return;
        }

        $this->newLine();
        $this->line("These no longer accept the panel's replies: {$installations->names($cutOff)}. On each, as root, run:");
        $this->line("  {$identity->pinCommand()}");
        $this->line("or run its enrollment command again ('convoy enrollment-command <node>').");
    }
}
