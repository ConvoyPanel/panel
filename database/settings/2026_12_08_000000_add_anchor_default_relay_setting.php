<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // The relay a node with none of its own uses for consoles. Null keeps
        // the previous behaviour: the browser connects to the agent directly.
        // Guarded for the same reason as anchor.panel_url: a settings row can
        // outlive this migration's own row in `migrations`.
        if (! $this->migrator->exists('anchor.default_relay_id')) {
            $this->migrator->add('anchor.default_relay_id', null);
        }
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('anchor.default_relay_id');
    }
};
