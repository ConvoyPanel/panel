<?php

namespace App\Models;

use App\Support\Webhooks\WebhookEvents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * An address the panel POSTs events to.
 *
 * @property int $id
 * @property string $uuid
 * @property ?string $description
 * @property string $url
 * @property string $secret
 * @property list<string> $events
 * @property bool $is_enabled
 * @property int $failed_attempts
 * @property ?CarbonImmutable $failing_since
 * @property ?string $previous_secret
 * @property ?CarbonImmutable $previous_secret_expires_at
 * @property ?int $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Webhook extends Model
{
    /** Where the enabled webhooks are cached; every audit entry asks for them. */
    public const CACHE_KEY = 'webhooks.enabled';

    /**
     * Failed attempts in a row that make a webhook count as failing. The first two are ten seconds
     * apart, so a receiver that restarts doesn't show up.
     */
    public const FAILING_AFTER = 3;

    /** How long deliveries are also signed with the secret before a rotation. */
    public const ROTATION_HOURS = 24;

    /** Stands in for the password of a URL that has one. */
    public const HIDDEN_PASSWORD = '********';

    protected $fillable = [
        'description',
        'url',
        'secret',
        'events',
        'is_enabled',
        'created_by',
        'failed_attempts',
        'failing_since',
    ];

    protected $hidden = ['secret', 'previous_secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'previous_secret_expires_at' => 'immutable_datetime',
            'failed_attempts' => 'integer',
            'failing_since' => 'immutable_datetime',
            'events' => 'array',
            'is_enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $webhook): void {
            $webhook->uuid ??= (string) Str::uuid();
        });

        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function subscribesTo(string $event): bool
    {
        return WebhookEvents::matches($this->events ?? [], $event);
    }

    /** Whether its receiver has stopped accepting deliveries. */
    public function isFailing(): bool
    {
        return $this->is_enabled && $this->failed_attempts >= self::FAILING_AFTER;
    }

    /** @param  Builder<Webhook>  $query */
    public function scopeFailing(Builder $query): void
    {
        $query->where('is_enabled', true)->where('failed_attempts', '>=', self::FAILING_AFTER);
    }

    /*
     * Both write past the model: deliveries of one webhook finish at the same time, and neither is
     * an edit of it.
     */

    public function recordSuccess(): void
    {
        if ($this->failed_attempts > 0) {
            $this->row()->update(['failed_attempts' => 0, 'failing_since' => null]);
        }
    }

    public function recordFailure(): void
    {
        $this->row()->increment('failed_attempts');
        $this->row()->whereNull('failing_since')->update(['failing_since' => CarbonImmutable::now()]);
    }

    private function row(): QueryBuilder
    {
        return static::query()->toBase()->where('id', $this->id);
    }

    /** Gives it a new secret and keeps the current one valid for {@see self::ROTATION_HOURS}. */
    public function rotateSecret(): void
    {
        $this->previous_secret = $this->secret;
        $this->previous_secret_expires_at = CarbonImmutable::now()->addHours(self::ROTATION_HOURS);
        $this->secret = self::generateSecret();
    }

    /**
     * The secrets to sign with, the current one first.
     *
     * @return non-empty-list<string>
     */
    public function signingSecrets(): array
    {
        return $this->previous_secret !== null && $this->previous_secret_expires_at?->isFuture()
            ? [$this->secret, $this->previous_secret]
            : [$this->secret];
    }

    /** The URL as it's shown and logged: `https://user:password@host` without the password. */
    public function displayUrl(): string
    {
        return (string) preg_replace('#^([a-z]+://[^/?\#@:]*):[^/?\#@]*@#i', '$1:'.self::HIDDEN_PASSWORD.'@', $this->url);
    }

    /** A fresh signing secret, prefixed so one found in a log is recognizable. */
    public static function generateSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<WebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /** @return HasOne<WebhookDelivery, $this> */
    public function latestDelivery(): HasOne
    {
        return $this->hasOne(WebhookDelivery::class)->latestOfMany();
    }
}
