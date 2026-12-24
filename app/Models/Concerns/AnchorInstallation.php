<?php

namespace App\Models\Concerns;

use App\Enums\Anchor\AnchorCompatibility;
use App\Enums\Anchor\AnchorMode;
use App\Enums\Anchor\PanelKeyStatus;
use App\Enums\Anchor\PanelTlsMode;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\PanelIdentity;
use App\Settings\AnchorSettings;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The half of a record that is an Anchor installation.
 *
 * Two tables carry one: a {@see Node} (whose agent columns are
 * `agent_`-prefixed, because a node has a Proxmox liveness of its own) and a
 * {@see Relay}.
 *
 * The column names differ, so the shared logic reaches them through the small
 * accessors each model implements rather than by naming columns. That keeps
 * "is this thing usable" in exactly one place — two copies of a version
 * comparison is how they end up disagreeing.
 */
trait AnchorInstallation
{
    abstract public function anchorName(): string;

    abstract public function anchorUuid(): ?string;

    abstract public function anchorSecret(): ?string;

    /**
     * The secret of an enrollment that hasn't checked in yet. Until it has,
     * {@see anchorSecret()} is the one before, and keeps working.
     */
    abstract public function anchorPendingSecret(): ?string;

    abstract public function anchorEnrolledAt(): ?Carbon;

    abstract public function anchorLastSeenAt(): ?Carbon;

    abstract public function anchorProtocolMin(): ?int;

    abstract public function anchorProtocolMax(): ?int;

    /** How the panel reaches this installation. Null until someone establishes it. */
    abstract public function anchorPublicUrl(): ?string;

    abstract public function anchorPanelUrlOverride(): ?string;

    /** What this installation runs as. Fixed for a node and a relay; recorded for a claim. */
    abstract public function anchorMode(): AnchorMode;

    /**
     * Writes what an installation just told us about itself.
     *
     * Each model maps the payload onto its own columns, because a node's agent
     * columns are prefixed to keep them apart from its Proxmox liveness.
     *
     * @param  array<string, mixed>  $payload
     */
    abstract public function recordAnchorHeartbeat(array $payload): void;

    /** The id of the panel key the installation last reported pinning. */
    abstract public function anchorPanelKey(): ?string;

    /** How its last connection to the panel was verified. */
    abstract public function anchorPanelTlsMode(): ?PanelTlsMode;

    /** Which of the panel's keys it has pinned. Null until it has enrolled. */
    public function anchorPanelKeyStatus(): ?PanelKeyStatus
    {
        if ($this->anchorUuid() === null || $this->anchorEnrolledAt() === null) {
            return null;
        }

        $id = $this->anchorPanelKey();

        if ($id === null) {
            return PanelKeyStatus::NONE;
        }

        $identity = app(PanelIdentity::class);
        $key = $identity->find($id);

        return match (true) {
            $key === null => PanelKeyStatus::RETIRED,
            $key->is($identity->primary()) => PanelKeyStatus::PINNED,
            default => PanelKeyStatus::PREVIOUS,
        };
    }

    /**
     * `anchor pin-panel-key` with the primary key, for an installation that
     * has no key pinned or one the panel no longer holds. Null otherwise.
     */
    public function anchorPanelKeyCommand(): ?string
    {
        return in_array($this->anchorPanelKeyStatus(), [PanelKeyStatus::NONE, PanelKeyStatus::RETIRED], true)
            ? app(PanelIdentity::class)->pinCommand()
            : null;
    }

    public function anchorCompatibility(): AnchorCompatibility
    {
        if ($this->anchorUuid() === null || $this->anchorEnrolledAt() === null) {
            return AnchorCompatibility::UNENROLLED;
        }

        $lastSeen = $this->anchorLastSeenAt();

        if ($lastSeen === null || $lastSeen->lt(now()->subMinutes(AnchorProtocol::STATUS_TTL_MINUTES))) {
            return AnchorCompatibility::OFFLINE;
        }

        $min = $this->anchorProtocolMin();
        $max = $this->anchorProtocolMax();

        if ($min === null || $max === null || $min > AnchorProtocol::VERSION || $max < AnchorProtocol::VERSION) {
            return AnchorCompatibility::INCOMPATIBLE;
        }

        return AnchorCompatibility::COMPATIBLE;
    }

    public function hasAnchor(): bool
    {
        return $this->anchorUuid() !== null;
    }

    /** @return list<string> what the installation last said it can do */
    abstract public function anchorCapabilities(): array;

    public function anchorCan(string $capability): bool
    {
        return in_array($capability, $this->anchorCapabilities(), true);
    }

    /**
     * The settings the panel hands this installation in each heartbeat reply.
     *
     * The panel is the one place these are edited. An installation that cannot
     * reach the panel at its old address never hears about a new one, which is
     * why the panel URL also keeps its override cascade.
     *
     * @return array<string, string>
     */
    public function anchorDeliveredSettings(): array
    {
        return ['panel_url' => $this->anchorPanelUrl().'/'];
    }

    /**
     * A short digest of {@see anchorDeliveredSettings()}.
     *
     * The installation echoes the revision it applied, so comparing the two
     * says whether a change has landed without the panel keeping a history.
     */
    public function anchorSettingsRevision(): string
    {
        $settings = $this->anchorDeliveredSettings();
        if ($this->anchorSettingsResent() > 0) {
            $settings['resent'] = $this->anchorSettingsResent();
        }
        ksort($settings);

        return substr(hash('sha256', (string) json_encode($settings)), 0, 16);
    }

    /** How often the same settings were sent once more, which gives them a new revision each time. */
    protected function anchorSettingsResent(): int
    {
        return 0;
    }

    /** @return array<string, string> the `config` object of a heartbeat reply */
    public function anchorConfigPayload(): array
    {
        return ['revision' => $this->anchorSettingsRevision(), ...$this->anchorDeliveredSettings()];
    }

    /** The revision the installation last reported applying, if it reports one. */
    abstract public function anchorAppliedRevision(): ?string;

    /** @return array{revision: string, message: string, retrying?: bool}|null the last revision it refused, and why */
    abstract public function anchorConfigError(): ?array;

    /** @param  array{revision: string, message: string, retrying?: bool}  $error */
    abstract public function recordAnchorConfigError(array $error): void;

    /**
     * Whether the installation runs what the panel currently hands out.
     *
     * Null when it cannot say: a build that predates delivered settings never
     * reports a revision, and calling that "out of date" would send an operator
     * looking for a change that was never made.
     */
    public function anchorSettingsApplied(): ?bool
    {
        if (! $this->anchorCan(AnchorProtocol::REMOTE_CONFIG_CAPABILITY)) {
            return null;
        }

        return $this->anchorAppliedRevision() === $this->anchorSettingsRevision();
    }

    /**
     * Guzzle options for requests the panel makes to this installation.
     *
     * Empty by default: a relay sits behind a proxy with a public certificate.
     * A node overrides it, because its agent serves the Proxmox certificate.
     *
     * @return array<string, mixed>
     */
    public function anchorHttpOptions(): array
    {
        return [];
    }

    /**
     * The client for every call the panel makes to this installation. A node's
     * also remembers when the node isn't answering.
     */
    public function anchorHttp(): PendingRequest
    {
        return Http::withOptions($this->anchorHttpOptions())
            ->connectTimeout(config('convoy.guzzle.connect_timeout'));
    }

    /**
     * Where this installation should reach the panel.
     *
     * The reverse of the public URL: an installation may sit on a network where
     * the panel's canonical address does not resolve (a private tunnel, a split
     * DNS horizon), so it can be pointed at one that does. Cascades its own
     * override over the panel-wide default, because a fleet usually shares one
     * such address and only occasionally needs them to differ.
     */
    public function anchorPanelUrl(): string
    {
        $override = $this->anchorPanelUrlOverride();

        return $override
            ? rtrim($override, '/')
            : app(AnchorSettings::class)->resolvedPanelUrl();
    }

    /**
     * Null when nobody has established how the panel reaches this installation.
     *
     * Returned rather than asserted away: a console that declines with a
     * sentence is recoverable, and a TypeError inside token issuance is not.
     */
    public function anchorWebsocketUrl(): ?string
    {
        $public = $this->anchorPublicUrl();

        if ($public === null) {
            return null;
        }

        $url = rtrim($public, '/').'/api/v1/console';

        return preg_replace('/^http/i', 'ws', $url) ?? $url;
    }
}
