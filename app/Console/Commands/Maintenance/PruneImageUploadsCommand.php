<?php

namespace App\Console\Commands\Maintenance;

use App\Services\Images\ChunkedUploadService;
use App\Services\ISOs\ISOService;
use Illuminate\Console\Command;

/**
 * Reclaims the disk of uploads nobody came back to: disk images that never
 * finished, and ISOs that were uploaded but not added to the library.
 *
 * The expensive kind of leftover: an abandoned Windows image is several
 * gigabytes that nothing references and no screen lists, so without this it
 * would sit on the panel's disk until someone noticed it by running out.
 */
class PruneImageUploadsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'maintenance:prune-image-uploads {--hours=}';

    /**
     * @var string
     */
    protected $description = 'Deletes unfinished disk image uploads, and uploaded ISOs that were never added.';

    public function handle(ChunkedUploadService $uploads, ISOService $isos): void
    {
        $hours = (int) ($this->option('hours') ?? config('convoy.artifacts.upload_ttl_hours', 24));

        $before = now()->subHours(max($hours, 1));

        $pruned = $uploads->pruneOlderThan($before);
        $prunedISOs = $isos->pruneUploads($before);

        $this->info(
            $pruned === 0
                ? 'No unfinished disk image uploads to clean up.'
                : "Deleted {$pruned} unfinished disk image uploads.",
        );

        if ($prunedISOs > 0) {
            $this->info("Deleted {$prunedISOs} uploaded ISOs that were never added.");
        }
    }
}
