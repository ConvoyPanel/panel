<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // Guarded for the same reason as the other settings: a row can outlive this migration's
        // own row in `migrations`.
        if (! $this->migrator->exists('mail.is_skipped')) {
            $this->migrator->add('mail.is_skipped', false);
        }
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('mail.is_skipped');
    }
};
