<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // Cloudflare and Quad9. A settings row can outlive this migration's own row in `migrations`.
        foreach ([
            'nameservers.ipv4' => ['1.1.1.1', '9.9.9.9'],
            'nameservers.ipv6' => ['2606:4700:4700::1111', '2620:fe::fe'],
        ] as $name => $value) {
            if (! $this->migrator->exists($name)) {
                $this->migrator->add($name, $value);
            }
        }
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('nameservers.ipv4');
        $this->migrator->deleteIfExists('nameservers.ipv6');
    }
};
