<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // Guarded for the same reason as the other settings: a row can outlive this migration's
        // own row in `migrations`.
        if (! $this->migrator->exists('mail.accept_self_signed_certificate')) {
            $this->migrator->add('mail.accept_self_signed_certificate', false);
        }
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('mail.accept_self_signed_certificate');
    }
};
