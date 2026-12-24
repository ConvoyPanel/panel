<?php

namespace App\Console\Commands\Maintenance;

use App\Services\Maintenance\DatabaseCheck;
use Illuminate\Console\Command;

/**
 * Run by the containers before they start (docker/entrypoint.d/45-convoy-database.sh), and by
 * `convoy restore` on a backup it has loaded but not put in place yet. Both go by the exit code.
 */
class CheckDatabaseCommand extends Command
{
    /** The database has been migrated by a release newer than this one. */
    public const NEWER = 3;

    /** The database was encrypted with another APP_KEY. */
    public const OTHER_KEY = 4;

    protected $description = 'Check that this release and APP_KEY belong to the database.';

    protected $signature = 'maintenance:check-database {--key-only : Leave out the check for a newer release}';

    protected $hidden = true;

    public function handle(DatabaseCheck $check): int
    {
        if (! $this->option('key-only') && $check->newerMigrations()->isNotEmpty()) {
            $this->line('The database is from a newer release than Convoy '.config('app.version').'.');

            return self::NEWER;
        }

        if (! $check->keyBelongs()) {
            $this->line('APP_KEY in .env isn\'t the one this database was encrypted with. Copy APP_KEY from the .env the database was used with.');

            return self::OTHER_KEY;
        }

        $check->remember();

        return self::SUCCESS;
    }
}
