<?php

namespace App\Models;

use App\Enums\Server\Backup\BackupFrequency;
use App\Models\Concerns\HasBackupCadence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one client changed about a backup policy on their own server.
 *
 * The cadence and keep count travel together: a client who changed the schedule
 * owns both, and "Reset to policy" clears both. A null frequency means the
 * client only turned the policy off, or turned it back on.
 *
 * Kept even when the admin later takes the permission back, and simply not
 * honoured: if they hand it back, the client's choice is still there.
 *
 * @property int $id
 * @property int $backup_policy_id
 * @property int $server_id
 * @property ?BackupFrequency $frequency
 * @property ?list<int> $weekdays
 * @property ?int $day_of_month
 * @property ?string $time
 * @property ?int $keep
 * @property bool $is_enabled
 * @property ?CarbonImmutable $next_run_at
 * @property ?CarbonImmutable $last_run_at
 * @property BackupPolicy $policy
 * @property Server $server
 */
class BackupPolicyOverride extends Model
{
    use HasBackupCadence;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    /** Mirror the column defaults, so a row made in this request already has them. */
    protected $attributes = [
        'is_enabled' => true,
    ];

    public static array $validationRules = [
        'backup_policy_id' => ['required', 'integer', 'exists:backup_policies,id'],
        'server_id' => ['required', 'integer', 'exists:servers,id'],
        'keep' => ['nullable', 'integer', 'min:1', 'max:1000'],
        'is_enabled' => ['sometimes', 'boolean'],
        'next_run_at' => ['nullable', 'date'],
        'last_run_at' => ['nullable', 'date'],
    ];

    public static function getRules(): array
    {
        return [...parent::getRules(), ...static::cadenceRules(nullable: true)];
    }

    protected function casts(): array
    {
        return [
            ...static::cadenceCasts(),
            'keep' => 'integer',
            'is_enabled' => 'boolean',
        ];
    }

    /**
     * Overrides are reached through their policy and server, never by URL.
     */
    public function getRouteKeyName(): string
    {
        return 'id';
    }

    /**
     * @return BelongsTo<BackupPolicy, $this>
     */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(BackupPolicy::class, 'backup_policy_id');
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** Drop the client's cadence and keep count, back to the policy's. */
    public function clearChanges(): static
    {
        $this->fill([
            'frequency' => null,
            'weekdays' => null,
            'day_of_month' => null,
            'time' => null,
            'keep' => null,
        ]);

        return $this;
    }

    /** Whether the row still says anything a policy would not. */
    public function isEmpty(): bool
    {
        return $this->frequency === null && $this->is_enabled;
    }
}
