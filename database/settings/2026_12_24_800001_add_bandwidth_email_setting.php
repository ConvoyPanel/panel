<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // Guarded like the other settings: the row outlives a schema rollback, and `add()` throws
        // on one that exists.
        if (! $this->migrator->exists('bandwidth.send_usage_emails')) {
            $this->migrator->add('bandwidth.send_usage_emails', true);
        }
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('bandwidth.send_usage_emails');
    }
};
