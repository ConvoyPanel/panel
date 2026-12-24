<?php

namespace App\Models;

use App\Enums\Anchor\AnchorMode;
use App\Enums\Anchor\PanelTlsMode;
use App\Models\Concerns\AnchorInstallation;
use App\Services\Anchor\BundledRelayService;
use App\Settings\AnchorSettings;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A shared public endpoint that routes console sessions to agents.
 *
 * The part of the old `anchors` table that genuinely is not a node: it has no
 * location, no Proxmox credentials and no capacity, and folding it into `nodes`
 * would have meant all of those going null on it and every placement query
 * growing a filter that one of them would eventually forget.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string|null $public_url
 * @property string|null $panel_url_override
 * @property string $secret
 * @property string|null $pending_secret Of an enrollment whose Anchor hasn't checked in yet.
 * @property int|null $enrollment_key_id
 * @property string|null $enrollment_token_hash
 * @property Carbon|null $enrollment_expires_at
 * @property Carbon|null $enrolled_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $last_heartbeat_at When it last called the panel itself.
 * @property string|null $heartbeat_url The address it called.
 * @property string|null $version
 * @property int|null $protocol_min
 * @property int|null $protocol_max
 * @property array<int, string>|null $capabilities
 * @property array<string, mixed>|null $reported_facts
 * @property string|null $config_revision
 * @property array{revision: string, message: string, retrying?: bool}|null $config_error
 * @property bool $bundled
 * @property string|null $panel_key The id of the panel key the relay has pinned.
 * @property PanelTlsMode|null $panel_tls_mode
 * @property string|null $panel_certificate_sha256
 */
class Relay extends Model
{
    use AnchorInstallation {
        anchorPanelKeyCommand as traitPanelKeyCommand;
    }
    use HasFactory;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $hidden = ['secret', 'pending_secret', 'enrollment_token_hash'];

    public static array $validationRules = [
        'uuid' => 'required|uuid',
        'name' => 'required|string|max:191',
        'public_url' => 'nullable|url:http,https|max:2048',
        'panel_url_override' => 'nullable|url:http,https|max:2048',
        'secret' => 'required|string|min:32',
        'enrollment_key_id' => 'nullable|integer|exists:anchor_enrollment_keys,id',
        'enrollment_token_hash' => 'nullable|string|size:64',
        'enrollment_expires_at' => 'nullable|date',
        'enrolled_at' => 'nullable|date',
        'last_seen_at' => 'nullable|date',
        'version' => 'nullable|string|max:191',
        'protocol_min' => 'nullable|integer|min:1',
        'protocol_max' => 'nullable|integer|min:1',
        'capabilities' => 'nullable|array',
        'reported_facts' => 'nullable|array',
    ];

    /** The column default, so a relay created in this request reads it too. */
    protected $attributes = [
        'bundled' => false,
    ];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'pending_secret' => 'encrypted',
            'enrollment_expires_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'protocol_min' => 'integer',
            'protocol_max' => 'integer',
            'capabilities' => 'array',
            'reported_facts' => 'array',
            'config_error' => 'array',
            'bundled' => 'boolean',
            'panel_tls_mode' => PanelTlsMode::class,
        ];
    }

    /** @return HasMany<Node, $this> */
    public function nodes(): HasMany
    {
        return $this->hasMany(Node::class, 'relay_id');
    }

    /** Whether consoles for nodes without a relay of their own go through this one. */
    public function isDefault(): bool
    {
        return app(AnchorSettings::class)->default_relay_id === $this->id;
    }

    /** How many nodes use it for their consoles. */
    public function usedByCount(): int
    {
        $ownNodes = (int) ($this->nodes_count ?? $this->nodes()->count());

        return $this->isDefault()
            ? $ownNodes + Node::query()->whereNull('relay_id')->whereNotNull('agent_uuid')->count()
            : $ownNodes;
    }

    /** @return BelongsTo<AnchorEnrollmentKey, $this> */
    public function enrollmentKey(): BelongsTo
    {
        return $this->belongsTo(AnchorEnrollmentKey::class, 'enrollment_key_id');
    }

    public function anchorName(): string
    {
        return $this->name;
    }

    public function anchorUuid(): ?string
    {
        return $this->uuid;
    }

    public function anchorSecret(): ?string
    {
        return $this->secret;
    }

    public function anchorPendingSecret(): ?string
    {
        return $this->pending_secret;
    }

    public function anchorEnrolledAt(): ?Carbon
    {
        return $this->enrolled_at;
    }

    public function anchorLastSeenAt(): ?Carbon
    {
        return $this->last_seen_at;
    }

    public function anchorProtocolMin(): ?int
    {
        return $this->protocol_min;
    }

    public function anchorProtocolMax(): ?int
    {
        return $this->protocol_max;
    }

    public function anchorPublicUrl(): ?string
    {
        return $this->bundled ? BundledRelayService::publicUrl() : $this->public_url;
    }

    public function anchorPanelUrlOverride(): ?string
    {
        return $this->bundled ? BundledRelayService::panelUrl() : $this->panel_url_override;
    }

    public function anchorMode(): AnchorMode
    {
        return AnchorMode::RELAY;
    }

    /** @return list<string> */
    public function anchorCapabilities(): array
    {
        return array_values($this->capabilities ?? []);
    }

    public function anchorAppliedRevision(): ?string
    {
        return $this->config_revision;
    }

    public function anchorConfigError(): ?array
    {
        return $this->config_error;
    }

    /** @param  array{revision: string, message: string, retrying?: bool}  $error */
    public function recordAnchorConfigError(array $error): void
    {
        $this->update(['config_error' => $error]);
    }

    /** @param array<string, mixed> $payload */
    public function recordAnchorHeartbeat(array $payload): void
    {
        $this->update([
            'last_seen_at' => now(),
            ...(array_key_exists('heartbeat_url', $payload) ? [
                'last_heartbeat_at' => now(),
                'heartbeat_url' => $payload['heartbeat_url'],
            ] : []),
            'version' => $payload['version'],
            'protocol_min' => $payload['protocol_min'],
            'protocol_max' => $payload['protocol_max'],
            'capabilities' => $payload['capabilities'],
            ...(array_key_exists('config_revision', $payload) ? [
                'config_revision' => $payload['config_revision'],
                'config_error' => $payload['config_error'] ?? null,
            ] : []),
            ...(array_key_exists('panel_key', $payload) ? ['panel_key' => $payload['panel_key']] : []),
            ...(array_key_exists('panel_tls_mode', $payload) ? [
                'panel_tls_mode' => $payload['panel_tls_mode'],
                'panel_certificate_sha256' => $payload['panel_certificate_sha256'] ?? null,
            ] : []),
        ]);
    }

    public function anchorPanelKey(): ?string
    {
        return $this->panel_key;
    }

    public function anchorPanelTlsMode(): ?PanelTlsMode
    {
        return $this->panel_tls_mode;
    }

    /** The bundled relay runs in the panel's stack, so its command runs through `convoy` on the panel's host. */
    public function anchorPanelKeyCommand(): ?string
    {
        $command = $this->traitPanelKeyCommand();

        return $command !== null && $this->bundled ? "convoy shell relay {$command}" : $command;
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
