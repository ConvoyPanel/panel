<?php

namespace App\Models;

use App\Enums\Server\Backup\BackupErrorCode;
use App\Enums\Server\Backup\BackupTrigger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $server_id
 * @property int $storage_id
 * @property bool $is_locked
 * @property string $name
 * @property BackupTrigger $trigger
 * @property ?int $backup_schedule_id
 * @property ?int $backup_policy_id
 * @property ?CarbonImmutable $scheduled_for
 * @property ?string $file_name
 * @property ?int $size
 * @property ?int $progress
 * @property ?string $task_upid
 * @property ?BackupErrorCode $error_code
 * @property ?string $error_message
 * @property ?CarbonImmutable $completed_at
 * @property ?CarbonImmutable $missing_since When its archive was first found gone from its storage
 * @property CarbonImmutable $created_at
 * @property Server $server
 * @property Storage $storage
 * @property ?BackupSchedule $schedule
 * @property ?BackupPolicy $policy
 */
class Backup extends Model
{
    use HasFactory;

    const UPDATED_AT = null;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    /** Mirrors the column default, so a backup made in this request already knows it. */
    protected $attributes = [
        'trigger' => 'manual',
    ];

    public static array $validationRules = [
        'uuid' => 'required|uuid',
        'server_id' => 'required|integer|exists:servers,id',
        'storage_id' => 'required|integer|exists:storages,id',
        'is_locked' => 'sometimes|boolean',
        'name' => 'required|string|min:1|max:40',
        'trigger' => 'sometimes|string|in:manual,schedule,policy',
        'backup_schedule_id' => 'nullable|integer|exists:backup_schedules,id',
        'backup_policy_id' => 'nullable|integer|exists:backup_policies,id',
        'scheduled_for' => 'nullable|date',
        'file_name' => 'nullable|string',
        'size' => 'nullable|numeric|min:0',
        'progress' => 'nullable|integer|min:0|max:100',
        'completed_at' => 'nullable|date',
        'missing_since' => 'nullable|date',
    ];

    /** Proxmox's words can run longer than the column, and a failure that isn't saved never ends. */
    protected function errorMessage(): Attribute
    {
        return Attribute::set(fn (?string $message) => $message === null ? null : Str::limit($message, 254, '…'));
    }

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
            'missing_since' => 'immutable_datetime',
            'size' => 'integer',
            'progress' => 'integer',
            'error_code' => BackupErrorCode::class,
            'trigger' => BackupTrigger::class,
            'scheduled_for' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }

    /**
     * The client schedule that took it, while that schedule exists.
     *
     * @return BelongsTo<BackupSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(BackupSchedule::class, 'backup_schedule_id');
    }

    /**
     * The admin policy that took it, while that policy exists.
     *
     * @return BelongsTo<BackupPolicy, $this>
     */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(BackupPolicy::class, 'backup_policy_id');
    }

    public function scopeSuccessful(Builder $query): void
    {
        $query->whereNull('error_code')
            ->whereNotNull('completed_at')
            ->whereNull('missing_since');
    }

    public function scopeFailed(Builder $query): void
    {
        $query->whereNotNull('error_code')
            ->whereNotNull('completed_at');
    }

    public function scopeRunning(Builder $query): void
    {
        $query->whereNull('completed_at');
    }

    /**
     * Backups that count toward a limit: still running, or finished with an archive to show
     * for it.
     *
     * Grouped so the OR cannot leak out and widen a caller's other constraints.
     */
    public function scopeNonFailed(Builder $query): void
    {
        $query->where(function (Builder $query) {
            $query->whereNull('completed_at')
                ->orWhere(fn (Builder $query) => $query->whereNull('error_code')->whereNull('missing_since'));
        });
    }

    /**
     * Backups created within the last $seconds (creation throttling).
     */
    public function scopeCreatedWithinSeconds(Builder $query, int $seconds): void
    {
        $query->where('created_at', '>=', now()->subSeconds($seconds));
    }
}
