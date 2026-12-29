<?php

namespace App\Models;

use App\Enums\Server\Backup\BackupErrorCode;
use App\Enums\Server\Backup\BackupTrigger;
use Carbon\CarbonImmutable;
use Closure;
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
 * @property ?int $node_id The node it was made on
 * @property ?string $guest_uuid SMBIOS UUID of the VM in it. Null when it isn't known.
 * @property bool $is_locked
 * @property string $name
 * @property BackupTrigger $trigger
 * @property ?int $backup_schedule_id
 * @property ?int $backup_policy_id
 * @property ?CarbonImmutable $scheduled_for
 * @property ?string $file_name
 * @property ?int $size
 * @property ?int $added_size Bytes it added to a backup server. Null anywhere else, and when it isn't known.
 * @property ?int $progress
 * @property ?string $task_upid
 * @property ?BackupErrorCode $error_code
 * @property ?string $error_message
 * @property ?CarbonImmutable $completed_at
 * @property ?CarbonImmutable $missing_since When its archive was first found gone from its storage
 * @property CarbonImmutable $created_at
 * @property Server $server
 * @property Storage $storage
 * @property ?Node $node
 * @property ?BackupSchedule $schedule
 * @property ?BackupPolicy $policy
 */
class Backup extends Model
{
    use HasFactory;

    const UPDATED_AT = null;

    /** What {@see self::countedSize()} is in SQL. */
    public const COUNTED_SIZE = 'coalesce(backups.added_size, backups.size)';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    /** Mirrors the column default, so a backup made in this request already knows it. */
    protected $attributes = [
        'trigger' => 'manual',
    ];

    public static array $validationRules = [
        'uuid' => 'required|uuid',
        'server_id' => 'required|integer|exists:servers,id',
        'storage_id' => 'required|integer|exists:storages,id',
        'guest_uuid' => 'nullable|uuid',
        'is_locked' => 'sometimes|boolean',
        'name' => 'required|string|min:1|max:40',
        'trigger' => 'sometimes|string|in:manual,schedule,policy',
        'backup_schedule_id' => 'nullable|integer|exists:backup_schedules,id',
        'backup_policy_id' => 'nullable|integer|exists:backup_policies,id',
        'scheduled_for' => 'nullable|date',
        'file_name' => 'nullable|string',
        'size' => 'nullable|numeric|min:0',
        'added_size' => 'nullable|integer|min:0',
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
            'added_size' => 'integer',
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
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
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
     * Whether a node can read it, and so restore it: it is on a storage of the node, or on a share
     * or backup server that the node uses too.
     */
    public function isReadableOn(Node $node): bool
    {
        if ($node->storages->contains($this->storage_id)) {
            // Without being shared, a storage of a cluster is another disk on each node.
            return $this->storage->is_pve_shared !== false || $this->node_id === null || $this->node_id === $node->id;
        }

        $target = $this->storage->remote_target;

        return $target !== null && $node->storages->contains(
            fn (Storage $storage): bool => $storage->remote_target === $target && $storage->stores_backups,
        );
    }

    /** The node it stayed on when its server moved, if the server's node can't read it. */
    public function leftOnNode(): ?Node
    {
        return $this->isReadableOn($this->server->node) ? null : $this->node ?? $this->storage->nodes->first();
    }

    /** Whether the VM in it isn't known to be the server's, so only an administrator can restore it. */
    public function isOfUnknownGuest(): bool
    {
        return $this->guest_uuid !== null
            && $this->server->smbios_uuid !== null
            && ! $this->server->hasHadGuest($this->guest_uuid);
    }

    /**
     * Whether the server may have a disk that was added after it, which a restore keeps. Of a disk
     * from before the panel kept that time, nobody knows.
     */
    public function isOlderThanADisk(): bool
    {
        return $this->server->disks->contains(fn (ServerDisk $disk): bool => ! $disk->is_primary
            && ($disk->created_at === null || $disk->created_at->greaterThanOrEqualTo($this->created_at)));
    }

    /**
     * Whether an archive of it may be on its storage. Of a failed one, that is when the panel never
     * learned how its task ended, or couldn't find what it had written.
     */
    public function mayHaveArchive(): bool
    {
        return $this->error_code === null
            || $this->file_name !== null
            || ($this->task_upid !== null && in_array($this->error_code, [BackupErrorCode::TIMEOUT, BackupErrorCode::ARCHIVE_MISSING], true));
    }

    /** What it counts toward the server's storage limit. Its full size, unless less is known. */
    public function countedSize(): int
    {
        return $this->added_size ?? (int) $this->size;
    }

    /** How much deleting it takes off what the server's backups count. */
    public function sizeFreedByDeletion(): int
    {
        $next = $this->nextOnBackupServer();

        return $this->countedSize() - ($next === null ? 0 : $this->sizeAdoptedBy($next));
    }

    public function delete(): ?bool
    {
        return $this->withServerLocked(function () {
            $this->fresh()?->handOverData();

            return parent::delete();
        });
    }

    /** Records that its archive is gone from its storage. */
    public function markMissing(): void
    {
        $this->withServerLocked(function () {
            // One that shows up again counts for nothing: the next one still counts its data.
            $isHandedOver = $this->fresh()?->handOverData() ?? false;

            $this->update([
                'missing_since' => now(),
                ...($isHandedOver ? ['added_size' => 0] : []),
            ]);
        });
    }

    /**
     * Counts its data for the next backup of the same guest, as this one goes.
     *
     * A backup server keeps whatever a later backup still uses, and that one counts only what it
     * added itself. Without this, deleting the first backup would leave the space it takes counted
     * for nobody.
     *
     * @return bool whether there was one to count it for
     */
    private function handOverData(): bool
    {
        $next = $this->nextOnBackupServer();
        $size = $next === null ? 0 : $this->sizeAdoptedBy($next);

        if ($size > 0) {
            $next->update(['added_size' => $next->added_size + $size]);
        }

        return $next !== null;
    }

    /**
     * Two backups that go at once would otherwise each hand their data to a row that is going too.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withServerLocked(Closure $callback): mixed
    {
        return $this->getConnection()->transaction(function () use ($callback) {
            Server::query()->whereKey($this->server_id)->lockForUpdate()->value('id');

            return $callback();
        });
    }

    /** A backup never counts for more than its full size, which is all it can use. */
    private function sizeAdoptedBy(self $next): int
    {
        return $next->added_size === null
            ? 0
            : max(0, min($this->countedSize(), (int) $next->size - $next->added_size));
    }

    /**
     * The backup of the same guest that came after it in the same place on a backup server. Its
     * data was compared with this one's.
     */
    private function nextOnBackupServer(): ?self
    {
        // A missing one's data was handed over when it went.
        if ($this->error_code !== null || $this->completed_at === null || $this->missing_since !== null) {
            return null;
        }

        // vm/100/2026-12-24T03:00:05Z
        if ($this->file_name === null || preg_match('#^\w+/\d+/#', $this->file_name, $matches) !== 1) {
            return null;
        }

        $target = $this->storage->remote_target;

        return self::query()
            ->where('server_id', $this->server_id)
            ->where(fn (Builder $query) => $query
                ->where('storage_id', $this->storage_id)
                ->when($target, fn (Builder $query) => $query->orWhereHas(
                    'storage',
                    fn (Builder $storages) => $storages->where('remote_target', $target),
                )))
            ->successful()
            ->where('file_name', 'like', "{$matches[0]}%")
            ->where('file_name', '>', $this->file_name)
            ->orderBy('file_name')
            ->first();
    }

    /**
     * Backups created within the last $seconds (creation throttling).
     */
    public function scopeCreatedWithinSeconds(Builder $query, int $seconds): void
    {
        $query->where('created_at', '>=', now()->subSeconds($seconds));
    }
}
