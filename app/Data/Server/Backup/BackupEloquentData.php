<?php

namespace App\Data\Server\Backup;

use App\Enums\Server\Backup\BackupErrorCode;
use App\Enums\Server\Backup\BackupTrigger;
use App\Models\Backup;
use App\Models\User;
use App\Support\Viewer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class BackupEloquentData extends Data
{
    public function __construct(
        public int $id,
        public string $uuid,
        public int $serverId,
        public int $storageId,
        public string $name,
        public ?string $description,
        public BackupTrigger $trigger,
        // The schedule or policy that took it, while that still exists.
        public ?string $scheduleName,
        public bool $isLocked,
        public ?BackupErrorCode $errorCode,
        public ?string $errorMessage,
        public ?string $fileName,
        public ?int $size,
        // Bytes it added to a backup server, which the storage limit then counts instead.
        public ?int $addedSize,
        // Percent written so far, while it runs.
        public ?int $progress,
        // Its archive was deleted outside Convoy, so it can't be restored.
        public bool $isMissing,
        // It stayed on another node when the server moved. It can't be restored from there, only
        // deleted.
        public bool $isLeftBehind,
        // That node, for staff.
        public ?string $leftOnNode,
        // Convoy doesn't know the VM in it as the server's, so only an administrator can restore it.
        public bool $isUnrecognized,
        // The server may have a disk added after it, which a restore keeps.
        public bool $hasNewerDisks,
        public ?CarbonImmutable $completedAt,
        public CarbonImmutable $createdAt,
    ) {}

    public static function fromModel(Backup $backup): self
    {
        $leftOnNode = $backup->leftOnNode();

        return new self(
            id: $backup->id,
            uuid: $backup->uuid,
            serverId: $backup->server_id,
            storageId: $backup->storage_id,
            name: $backup->name,
            description: $backup->description,
            trigger: $backup->trigger ?? BackupTrigger::MANUAL,
            scheduleName: match ($backup->trigger) {
                BackupTrigger::SCHEDULE => $backup->schedule?->name,
                BackupTrigger::POLICY => $backup->policy?->name,
                default => null,
            },
            isLocked: (bool) $backup->is_locked,
            // The code is a safe, friendly enum shown to the backup owner; the
            // raw Proxmox message can leak node internals, so it is admin-only.
            errorCode: $backup->error_code,
            errorMessage: Auth::user() instanceof User && Auth::user()->isAdmin()
                ? $backup->error_message
                : null,
            fileName: $backup->file_name,
            size: $backup->getRawOriginal('size') !== null ? (int) $backup->size : null,
            addedSize: $backup->added_size,
            // The last percent it was at is no use once it has ended.
            progress: $backup->completed_at === null ? $backup->progress : null,
            isMissing: $backup->missing_since !== null,
            isLeftBehind: $leftOnNode !== null,
            leftOnNode: Viewer::isStaff() ? $leftOnNode?->display_name : null,
            isUnrecognized: $backup->isOfUnknownGuest(),
            hasNewerDisks: $backup->isOlderThanADisk(),
            completedAt: $backup->completed_at
                ? CarbonImmutable::parse($backup->completed_at)
                : null,
            createdAt: CarbonImmutable::parse($backup->created_at),
        );
    }
}
