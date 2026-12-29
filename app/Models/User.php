<?php

namespace App\Models;

use App\Enums\Admin\AdminPermission;
use App\Enums\Api\ApiKeyType;
use App\Enums\User\UserType;
use App\Notifications\PasswordResetRequested;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Eloquent;
use Illuminate\Auth\Authenticatable;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\NewAccessToken;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $email
 * @property string|null $avatar_path
 * @property Carbon|null $suspended_at
 * @property ?string $pending_email The address it is changing to. See EmailChangeService.
 * @property ?string $pending_email_token Hash of the token in the link sent there.
 * @property ?CarbonImmutable $pending_email_expires_at
 * @property UserType $type
 * @property ?int $admin_role_id
 * @property ?AdminRole $adminRole
 * @property bool $is_root_admin
 * @property Carbon|null $last_active_at
 * @property array<string, string|list<int>>|null $dismissed_update_notices Written by UpdateNoticeService.
 *
 * @mixin Eloquent
 */
class User extends Model implements AuthenticatableContract, AuthorizableContract, CanResetPasswordContract, HasLocalePreference, HasPasskeys
{
    use Authenticatable, Authorizable, CanResetPassword, HasApiTokens, HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'type',
        'admin_role_id',
        'external_id',
        'locale',
        // Not a column. See the is_root_admin attribute below: it reads and writes the Superadmin
        // role, so `create(['is_root_admin' => true])` makes a Superadmin.
        'is_root_admin',
    ];

    /**
     * Rules verifying that the data being stored matches the expectations of the database.
     */
    public static array $validationRules = [
        'email' => 'required|email|between:1,191|unique:users,email',
        'name' => 'required|string|between:1,191',
        'external_id' => 'sometimes|nullable|string|max:191|unique:users,external_id',
        'password' => ['sometimes', 'min:8', 'max:191', 'regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])(?=.*[!@#\$%\^&\*])(?=.{8,})/u', 'string'],
        'type' => 'sometimes|string|in:standard,guest',
        'admin_role_id' => 'sometimes|nullable|integer|exists:admin_roles,id',
        'is_root_admin' => 'boolean',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pending_email_token',
        'email_verified_at',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
    ];

    /**
     * The column default, mirrored in PHP.
     *
     * The database default only applies to the row; a freshly created model would still read
     * `type` as null until it was refreshed, and every payload built from it would fail on a
     * non-nullable enum.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => UserType::STANDARD->value,
    ];

    /** @see superadminRoleId() */
    private static ?int $superadminRoleId = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'type' => UserType::class,
            'last_active_at' => 'datetime',
            'suspended_at' => 'datetime',
            'pending_email_expires_at' => 'immutable_datetime',
            'dismissed_update_notices' => 'array',
        ];
    }

    /**
     * Whether an admin has suspended the account. A suspended account can't sign in or use
     * its API keys, and its servers are suspended with it. See UserSuspensionService.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * Full administrator, expressed as the Superadmin role.
     *
     * Not a column. It stands in for the old `root_admin` column, for the call sites that mean
     * "unrestricted admin" (Horizon's gate, staff-only fields in the audit payloads) and for the
     * provisioning paths that write it: `p:make-user`, the seeders, the OAuth service and the
     * admin user form.
     *
     * Query builders cannot see this. Anything filtering or sorting on admin status goes through
     * `admin_role_id`.
     */
    /**
     * Stored lowercase. Postgres compares text case-sensitively, so a mixed-case address could
     * neither sign in typed another way nor be caught as a duplicate of the same mailbox.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => $value === null ? null : mb_strtolower(trim($value)),
        );
    }

    protected function isRootAdmin(): Attribute
    {
        return Attribute::make(
            // Compared against the cached id rather than loading the relation, so reading this in
            // a loop (an audit page maps it per row) stays one query for the whole request.
            get: fn (): bool => $this->admin_role_id !== null
                && $this->admin_role_id === self::superadminRoleId(),
            set: fn (mixed $value): array => [
                'admin_role_id' => filter_var($value, FILTER_VALIDATE_BOOL)
                    ? self::superadminRoleId()
                    : null,
            ],
            // Not cached: Eloquent writes a cached attribute back through its setter on save, so
            // reading this before an update would put `admin_role_id` back to what it read.
        );
    }

    /**
     * The Superadmin role's id, resolved once per process.
     *
     * Memoized because `is_root_admin` is read per row on listing payloads. {@see forgetRoleCache()}
     * clears it, which the test suite needs after a database refresh.
     */
    public static function superadminRoleId(): ?int
    {
        return self::$superadminRoleId ??= AdminRole::query()
            ->where('is_superadmin', '=', true)
            ->value('id');
    }

    public static function forgetRoleCache(): void
    {
        self::$superadminRoleId = null;
    }

    /**
     * @return BelongsTo<AdminRole, $this>
     */
    public function adminRole(): BelongsTo
    {
        return $this->belongsTo(AdminRole::class);
    }

    /** Whether this account can reach the admin area at all. */
    public function isAdmin(): bool
    {
        return $this->admin_role_id !== null;
    }

    public function isGuest(): bool
    {
        return $this->type === UserType::GUEST;
    }

    /**
     * Whether the account's role grants a specific admin permission.
     *
     * The role is loaded once and cached on the model, so repeated checks across a request cost
     * one query. A Superadmin answers true to everything, including permissions a later release
     * adds -- which is what makes migrating existing `root_admin` accounts onto it safe.
     */
    public function hasAdminPermission(AdminPermission $permission): bool
    {
        if ($this->admin_role_id === null) {
            return false;
        }

        $this->loadMissing('adminRole');

        return (bool) $this->adminRole?->grants($permission);
    }

    /** Whether the application tokens this account made still work. */
    public function mayManageTokens(): bool
    {
        return ! $this->isSuspended() && $this->hasAdminPermission(AdminPermission::TOKENS_MANAGE);
    }

    /** @return list<AdminPermission> */
    public function adminPermissions(): array
    {
        if ($this->admin_role_id === null) {
            return [];
        }

        $this->loadMissing('adminRole');

        return $this->adminRole?->grantedPermissions() ?? [];
    }

    /**
     * Servers shared with this account by their owners.
     *
     * @return HasMany<ServerSubuser, $this>
     */
    public function serverShares(): HasMany
    {
        return $this->hasMany(ServerSubuser::class);
    }

    /**
     * The outstanding invitation, if the account has never set a password.
     *
     * A HasOne rather than a lookup because the unique index on `user_invites.user_id` makes at
     * most one possible, and the sharing screen asks "have they accepted yet?" per row.
     *
     * @return HasOne<UserInvite, $this>
     */
    public function invite(): HasOne
    {
        return $this->hasOne(UserInvite::class);
    }

    /**
     * Where this account's picture is served from, or null when it has none.
     *
     * A path rather than a stored URL: the file lives on a swappable disk and
     * the panel is what serves it, so the address is derived at read time.
     */
    /**
     * The language mail and notifications go out in: the one they picked, else the panel default.
     */
    public function preferredLocale(): string
    {
        return Locales::toLaravel($this->locale ?? Locales::default());
    }

    public function avatarUrl(): ?string
    {
        // `avatar_path` already carries the `avatars/` prefix the serving route
        // matches on, so it is the whole path -- not a segment to prepend to.
        //
        // The URL drops the file's `.webp`. The image's Caddyfile marks any path
        // ending in an image extension `public` for a year before PHP runs, and
        // FrankenPHP adds PHP's headers next to it rather than replacing it, so
        // a `.webp` URL went out with `public` and `private` at once.
        return $this->avatar_path
            ? url('/'.Str::beforeLast($this->avatar_path, '.webp'))
            : null;
    }

    public function createToken(
        string $name,
        ApiKeyType $type,
        array $abilities = ['*'],
    ): NewAccessToken {
        $token = $this->tokens()->create([
            'type' => $type,
            'name' => $name,
            'token' => hash('sha256', $plainTextToken = Str::random(40)),
            'abilities' => $abilities,
        ]);

        return new NewAccessToken($token, $token->getKey().'|'.$plainTextToken);
    }

    /**
     * @return HasMany<Server, $this>
     */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    /**
     * The account's own API keys, as opposed to every token whose `tokenable` happens to be this
     * row: an application token is minted by an admin against their own user but belongs to the
     * panel, and nothing on the account surface can see or revoke it.
     *
     * Constrained on the relation rather than at each call site so that route scope-binding
     * (`/users/{user}/api-keys/{apiKey}`) refuses an application token id with a 404.
     *
     * @return MorphMany<PersonalAccessToken, $this>
     */
    public function apiKeys(): MorphMany
    {
        return $this->morphMany(PersonalAccessToken::class, 'tokenable')
            ->where('type', '=', ApiKeyType::ACCOUNT->value);
    }

    /**
     * The account's signed-in browser sessions, as recorded alongside the session store.
     *
     * @return HasMany<SessionRecord, $this>
     */
    public function sessionRecords(): HasMany
    {
        return $this->hasMany(SessionRecord::class);
    }

    /**
     * @return HasMany<Passkey, $this>
     */
    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class);
    }

    /** A password login needs either supported second-factor method. */
    public function hasEnabledSecondFactor(): bool
    {
        return $this->hasEnabledTwoFactorAuthentication() || $this->passkeys()->exists();
    }

    public function getPassKeyName(): string
    {
        return $this->email;
    }

    public function getPassKeyId(): string
    {
        return $this->uuid;
    }

    public function getPassKeyDisplayName(): string
    {
        return $this->name;
    }

    /**
     * The panel's own reset email instead of the framework's. Laravel's version renders through
     * its markdown theme and links to a `password.reset` route this panel does not have.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new PasswordResetRequested($token));
    }

    /**
     * @return HasMany<SSHKey, $this>
     */
    public function sshKeys(): HasMany
    {
        return $this->hasMany(SSHKey::class);
    }

    /**
     * @return HasMany<OAuthConnection, $this>
     */
    public function oauthConnections(): HasMany
    {
        return $this->hasMany(OAuthConnection::class);
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (User $user): void {
            $user->uuid = Str::uuid()->toString();
        });

        // Somebody else may have asked for the address that waits. Whoever takes the account back
        // sets a password or corrects the email, and the link must not undo that.
        static::updating(function (User $user): void {
            if ($user->pending_email !== null && $user->isDirty(['email', 'password'])) {
                $user->forceFill([
                    'pending_email' => null,
                    'pending_email_token' => null,
                    'pending_email_expires_at' => null,
                ]);
            }
        });
    }
}
