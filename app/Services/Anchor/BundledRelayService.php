<?php

namespace App\Services\Anchor;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\Relay;
use App\Settings\AnchorSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The relay that ships with the panel.
 *
 * It runs as a container next to the panel and answers under /relay on the
 * panel's own domain, so a fresh install has a console path that works for
 * every viewer with nothing to configure. It enrolls with a token from the
 * panel's .env rather than one cut on the Relays page, because nobody is there
 * to cut one when the stack first starts.
 *
 * Its addresses are derived, not stored: the public one follows APP_URL and the
 * one it reaches the panel on is the stack's internal listener. Storing either
 * would leave it pointing at the old domain after APP_URL changes.
 */
class BundledRelayService
{
    /** docker/caddy/convoy-internal.caddyfile */
    private const INTERNAL_PORT = 8081;

    public function __construct(private AnchorSettings $settings) {}

    public function matches(string $token): bool
    {
        $expected = config('convoy.relay.token');

        return is_string($expected) && $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * Whether the request came in where the relay container would send it: the listener that only
     * the Compose network can reach. The token never expires and can be used again, so on the
     * public site a leaked one would let anyone re-key the relay and take over its consoles.
     *
     * The web server says which port it took the request on (see the Dockerfile). Without that,
     * under another web server or with a relay pointed elsewhere, there's nothing to go by.
     */
    public function accepts(Request $request): bool
    {
        $port = $request->server('CONVOY_LISTENER_PORT');

        return blank($port)
            || parse_url(self::panelUrl(), PHP_URL_PORT) !== self::INTERNAL_PORT
            || (int) $port === self::INTERNAL_PORT;
    }

    /**
     * Admits the relay container, creating its row the first time.
     *
     * Every enrollment rotates the secret, like any other, so restarting the
     * container with a fresh volume re-keys it instead of leaving two copies
     * of a credential valid.
     *
     * @param  array<string, mixed>  $report
     */
    public function enroll(array $report): Relay
    {
        $relay = DB::transaction(function () use ($report) {
            $relay = Relay::where('bundled', true)->lockForUpdate()->first();
            $created = $relay === null;

            $relay ??= new Relay([
                'uuid' => (string) Str::uuid(),
                'name' => 'Bundled relay',
                'bundled' => true,
            ]);

            $relay->fill([
                'secret' => Str::random(64),
                'enrolled_at' => now(),
                'enrollment_token_hash' => null,
                'enrollment_expires_at' => null,
                'version' => Arr::get($report, 'version'),
                'protocol_min' => Arr::get($report, 'protocol.min'),
                'protocol_max' => Arr::get($report, 'protocol.max'),
                'capabilities' => is_array(Arr::get($report, 'capabilities'))
                    ? array_values(Arr::get($report, 'capabilities'))
                    : $relay->capabilities,
            ])->save();

            if ($created) {
                Audit::record(
                    AuditEvent::ADMIN_RELAY_CREATED,
                    subject: $relay,
                    properties: ['name' => $relay->name, 'bundled' => true],
                );
            }

            return $relay;
        });

        // Only claims the default when nobody has chosen one. An operator who
        // picked a relay of their own keeps it across a panel restart.
        if ($this->settings->default_relay_id === null || $this->settings->defaultRelay() === null) {
            $this->settings->default_relay_id = $relay->id;
            $this->settings->save();
        }

        return $relay;
    }

    /** Where browsers reach it: the panel's own domain, under the relay path. */
    public static function publicUrl(): string
    {
        return rtrim((string) config('app.url'), '/').config('convoy.relay.path');
    }

    /** Where it reaches the panel from inside the stack. */
    public static function panelUrl(): string
    {
        return rtrim((string) config('convoy.relay.panel_url'), '/');
    }
}
