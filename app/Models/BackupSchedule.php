<?php

namespace App\Models;

use App\Enums\Server\Backup\BackupFrequency;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Models\Concerns\HasBackupCadence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A recurring backup a client set up on their own server.
 *
 * @property int $id
 * @property string $uuid
 * @property int $server_id
 * @property string $name
 * @property BackupFrequency $frequency
 * @property ?list<int> $weekdays
 * @property ?int $day_of_month
 * @property string $time
 * @property int $keep
 * @property BackupMode $mode
 * @property BackupCompressionType $compression_type
 * @property bool $is_enabled
 * @property ?CarbonImmutable $next_run_at
 * @property ?CarbonImmutable $last_run_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property Server $server
 */
class BackupSchedule extends Model
{
    use HasBackupCadence, HasFactory;

    protected $guarded = ['id', 'uuid', 'created_at', 'updated_at'];

    /** Mirror the column defaults, so a row made in this request already has them. */
    protected $attributes = [
        'is_enabled' => true,
    ];

    public static array $validationRules = [
        'server_id' => ['required', 'integer', 'exists:servers,id'],
        'name' => ['required', 'string', 'min:1', 'max:40'],
        'keep' => ['required', 'integer', 'min:1', 'max:1000'],
        'mode' => ['required', 'string', 'in:snapshot,suspend,kill'],
        'compression_type' => ['required', 'string', 'in:none,lzo,gzip,zstd'],
        'is_enabled' => ['sometimes', 'boolean'],
        'next_run_at' => ['nullable', 'date'],
        'last_run_at' => ['nullable', 'date'],
    ];

    public static function getRules(): array
    {
        return [...parent::getRules(), ...static::cadenceRules()];
    }

    protected function casts(): array
    {
        return [
            ...static::cadenceCasts(),
            'keep' => 'integer',
            'mode' => BackupMode::class,
            'compression_type' => BackupCompressionType::class,
            'is_enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $schedule): void {
            $schedule->uuid ??= (string) Str::uuid();
        });
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return HasMany<Backup, $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }
}
