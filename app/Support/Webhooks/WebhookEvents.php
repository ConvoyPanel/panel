<?php

namespace App\Support\Webhooks;

use App\Enums\Audit\AuditEvent;
use App\Enums\Webhook\WebhookEvent;
use Illuminate\Support\Str;

/**
 * What a webhook can subscribe to: the short list in {@see WebhookEvent}, and
 * every audit event under its audit name, so anything the audit log records an
 * integration can hear about.
 *
 * A subscription is a list of names, or patterns ending in `*` (`server.*`, or `*` for all).
 */
final class WebhookEvents
{
    public const SERVER_INSTALLATION_COMPLETED = 'server.installation.completed';

    public const SERVER_INSTALLATION_FAILED = 'server.installation.failed';

    public const SERVER_MIGRATION_COMPLETED = 'server.migration.completed';

    public const SERVER_MIGRATION_FAILED = 'server.migration.failed';

    public const SERVER_BACKUP_COMPLETED = 'server.backup.completed';

    public const SERVER_BACKUP_FAILED = 'server.backup.failed';

    /** Sent by the test button, and only to the webhook being tested. */
    public const PING = 'webhook.ping';

    /**
     * Results of background work under the names they had before {@see WebhookEvent}, each of which
     * has a new one there. Kept for the webhooks that use them.
     *
     * @return list<string>
     */
    public static function former(): array
    {
        return [
            self::SERVER_INSTALLATION_COMPLETED,
            self::SERVER_INSTALLATION_FAILED,
            self::SERVER_MIGRATION_COMPLETED,
            self::SERVER_MIGRATION_FAILED,
            self::SERVER_BACKUP_COMPLETED,
            self::SERVER_BACKUP_FAILED,
        ];
    }

    /** @return list<string> Every event a webhook can subscribe to, the common ones first. */
    public static function all(): array
    {
        return [
            ...array_column(WebhookEvent::cases(), 'value'),
            ...self::former(),
            ...array_map(
                fn (AuditEvent $event): string => $event->value,
                array_filter(AuditEvent::cases(), fn (AuditEvent $event): bool => ! $event->isRetired()),
            ),
        ];
    }

    /** Whether a subscription entry names a real event, or a pattern that matches at least one. */
    public static function isValidSubscription(string $entry): bool
    {
        if ($entry === '*') {
            return true;
        }

        $events = self::all();

        if (str_ends_with($entry, '*')) {
            return collect($events)->contains(fn (string $event) => Str::is($entry, $event));
        }

        return in_array($entry, $events, true);
    }

    /** @param  list<string>  $subscribed */
    public static function matches(array $subscribed, string $event): bool
    {
        foreach ($subscribed as $entry) {
            if ($entry === $event || (str_ends_with($entry, '*') && Str::is($entry, $event))) {
                return true;
            }
        }

        return false;
    }
}
