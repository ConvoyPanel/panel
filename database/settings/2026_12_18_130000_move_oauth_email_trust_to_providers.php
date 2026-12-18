<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/*
 * "Match by email" was one switch for every provider, on by default: any provider asserting an
 * account's verified email signed in to it, admins included, with no password or second factor.
 * It becomes a switch on each provider, and every provider starts with it off, whatever the old
 * value was. An admin turns it back on for a provider they trust to vouch for email addresses.
 *
 * Guarded per property, as the other settings migrations are.
 */
return new class extends SettingsMigration
{
    private const PROVIDERS = ['google', 'github', 'gitlab', 'oidc'];

    public function up(): void
    {
        foreach (self::PROVIDERS as $provider) {
            if (! $this->migrator->exists("oauth.{$provider}_trust_email")) {
                $this->migrator->add("oauth.{$provider}_trust_email", false);
            }
        }

        $this->migrator->deleteIfExists('oauth.link_by_verified_email');
    }

    public function down(): void
    {
        foreach (self::PROVIDERS as $provider) {
            $this->migrator->deleteIfExists("oauth.{$provider}_trust_email");
        }

        if (! $this->migrator->exists('oauth.link_by_verified_email')) {
            $this->migrator->add('oauth.link_by_verified_email', false);
        }
    }
};
