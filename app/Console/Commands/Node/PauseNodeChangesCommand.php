<?php

namespace App\Console\Commands\Node;

use App\Services\Nodes\NodeChangePause;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;

/**
 * What `convoy restore` does for an install whose database is its own, which is restored with the
 * provider's tooling.
 */
class PauseNodeChangesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'nodes:pause-changes {--backup-time= : When the backup was made that was restored}';

    /**
     * @var string
     */
    protected $description = 'Keep the panel from changing anything on the nodes until an admin has compared the servers.';

    public function handle(NodeChangePause $pause): int
    {
        try {
            $backupMadeAt = $this->option('backup-time') === null ? null : CarbonImmutable::parse($this->option('backup-time'));
        } catch (InvalidFormatException) {
            $this->components->error("\"{$this->option('backup-time')}\" isn't a time. Write it like 2026-12-23T07:44:00Z.");

            return self::FAILURE;
        }

        $pause->begin($backupMadeAt);

        $this->components->info('Changes to nodes are paused. Compare the servers in the admin area and press Continue.');

        return self::SUCCESS;
    }
}
