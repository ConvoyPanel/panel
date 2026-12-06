<?php

namespace App\Settings;

use App\Models\Relay;
use Spatie\LaravelSettings\Settings;

/**
 * Panel-wide Anchor defaults. Currently the middle tier of the panel-URL
 * cascade that decides how an Anchor reaches this panel:
 *
 *   anchor.panel_url_override -> these defaults -> config('app.url')
 *
 * It exists because the common case is one panel address that every Anchor
 * needs and APP_URL cannot supply (a private tunnel, a split DNS horizon),
 * which per-Anchor overrides would force you to repeat on every record. The
 * per-Anchor field remains for fleets whose Anchors genuinely reach the panel
 * at different addresses.
 */
class AnchorSettings extends Settings
{
    /**
     * Where Anchors should reach the panel, or an empty string to use APP_URL.
     *
     * Stored as a string rather than a nullable one so the shape never changes;
     * {@see resolvedPanelUrl()} treats empty as "not set".
     */
    public string $panel_url = '';

    /**
     * The relay consoles go through for a node that names none of its own.
     *
     * Null sends the browser to the agent directly, which only works where
     * every viewer can reach the node. The relay bundled with the panel sets
     * itself here when it is created.
     */
    public ?int $default_relay_id = null;

    /**
     * The panel address an installation with no override of its own is told to
     * call. The bottom two tiers of the cascade, resolved.
     */
    public function resolvedPanelUrl(): string
    {
        return rtrim($this->panel_url ?: config('app.url'), '/');
    }

    public function defaultRelay(): ?Relay
    {
        return $this->default_relay_id !== null ? Relay::find($this->default_relay_id) : null;
    }

    public static function group(): string
    {
        return 'anchor';
    }
}
