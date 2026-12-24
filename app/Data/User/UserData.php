<?php

namespace App\Data\User;

use App\Data\Admin\AdminRoleData;
use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Enums\User\UserType;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\StaffSession;
use App\Services\Users\EmailChangeService;
use App\Support\Viewer;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;
use Spatie\LaravelData\Optional;

#[MapInputName(SnakeCaseMapper::class)]
class UserData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        /** The id an integration knows this account by. */
        public ?string $externalId,
        public ?string $avatarUrl,
        /**
         * Where the account came from. A guest exists only because somebody shared a server with
         * an address that had no account; it is never a customer of the provider, and every admin
         * surface that lists accounts says which is which.
         */
        public UserType $type,
        /** Holds the unrestricted Superadmin role. Narrower roles answer false. */
        public bool $isRootAdmin,
        /** The admin role, or null for an account with no admin access at all. */
        public ?AdminRoleData $adminRole,
        public int|Optional $serversCount,
        public ?CarbonImmutable $createdAt,
        /** When an admin suspended the account, or null. See UserSuspensionService. */
        public ?CarbonImmutable $suspendedAt,
        /*
         * Everything below belongs to the admin detail page and is Optional on purpose. This same
         * object is the payload of `/api/client/v1/user` and of `createdBy` on an API key, and those
         * responses have no business carrying an account's credential inventory — an Optional that
         * is never filled is omitted from the JSON entirely, so they stay exactly as they were.
         *
         * {@see self::detail()} is the only thing that fills them.
         */
        public int|Optional $apiKeysCount = new Optional,
        public int|Optional $sshKeysCount = new Optional,
        public int|Optional $passkeysCount = new Optional,
        public int|Optional $oauthConnectionsCount = new Optional,
        public bool|Optional $twoFactorEnabled = new Optional,
        public CarbonImmutable|Optional|null $lastLoginAt = new Optional,
        public string|Optional|null $lastLoginIp = new Optional,
        public UserResourcesData|Optional $resources = new Optional,
        /**
         * When the account's invite link lapses (or lapsed), or null when it has none: it was
         * redeemed, revoked, or the account was created with a password.
         */
        public CarbonImmutable|Optional|null $inviteExpiresAt = new Optional,
        /*
         * What this account may change about itself. Filled only by {@see self::forSelf()}, which
         * is what the endpoints returning the *signed-in* user use — an admin listing other people
         * has no use for their capabilities, and `createdBy` on an API key certainly does not.
         */
        public AccountCapabilitiesData|Optional $accountCapabilities = new Optional,
        /**
         * What this account may reach in the admin area, so the sidebar can leave out sections it
         * would only 403 on. Filled by {@see self::forSelf()} alone -- one person's reach is
         * nobody else's business.
         *
         * @var list<AdminPermission>|Optional
         */
        public array|Optional $adminPermissions = new Optional,
        /**
         * The language the account picked, as a BCP 47 tag, or null to follow the browser and the
         * panel default. Filled by {@see self::forSelf()} alone.
         */
        public string|Optional|null $locale = new Optional,
        /**
         * Whether somebody of the staff is in this account with "Sign in as". Filled by
         * {@see self::forSelf()} alone.
         */
        public bool|Optional $isStaffSession = new Optional,
        /**
         * The address the account is changing to, until the link sent there is opened or runs out.
         * Filled by {@see self::forSelf()} alone, like the next one.
         */
        public string|Optional|null $pendingEmail = new Optional,
        /** Whether a new email has to be confirmed. Not on a panel that can't send mail. */
        public bool|Optional $needsEmailConfirmation = new Optional,
    ) {}

    public static function fromModel(User $user): self
    {
        $data = new self(
            id: $user->id,
            name: $user->name,
            email: $user->email,
            externalId: $user->external_id,
            avatarUrl: $user->avatarUrl(),
            type: $user->type,
            isRootAdmin: (bool) $user->is_root_admin,
            adminRole: $user->admin_role_id === null || $user->adminRole === null
                ? null
                : AdminRoleData::from($user->adminRole),
            serversCount: isset($user->servers_count)
                ? (int) $user->servers_count
                : Optional::create(),
            createdAt: $user->created_at
                ? CarbonImmutable::parse($user->created_at)
                : null,
            suspendedAt: $user->suspended_at
                ? CarbonImmutable::parse($user->suspended_at)
                : null,
        );

        // Enough to say who made a key or a token.
        return Viewer::isStaffWithout(AdminPermission::USERS_READ) ? $data->only('id', 'name', 'avatarUrl') : $data;
    }

    /**
     * The signed-in account, as returned to itself: the base payload plus the policy the account
     * screen reads to decide which fields to offer.
     *
     * Takes the resolved capabilities rather than the resolver so this stays a plain mapper, and
     * so the caller is the one that decided whose policy this is.
     */
    public static function forSelf(User $user, AccountCapabilitiesData $capabilities): self
    {
        $base = self::fromModel($user);

        $base->accountCapabilities = $capabilities;
        $base->adminPermissions = $user->adminPermissions();
        $base->locale = $user->locale;
        $base->isStaffSession = app(StaffSession::class)->staff($user) !== null;
        $base->pendingEmail = $user->pending_email_expires_at?->isFuture() ? $user->pending_email : null;
        $base->needsEmailConfirmation = app(EmailChangeService::class)->needsConfirmation();

        return $base;
    }

    /**
     * The whole account, for the admin's user detail page: what it owns, and every credential that
     * can be used to sign in as it.
     *
     * Three queries — the counts, the resource aggregate, and the last login — rather than loading
     * four collections to call `count()` on each.
     */
    public static function detail(User $user): self
    {
        $user->loadCount([
            'servers',
            'sshKeys',
            'passkeys',
            'oauthConnections',
            // `apiKeys`, not `tokens`: the relation already excludes application tokens, which
            // belong to the panel rather than to the person and are invisible on this page.
            'apiKeys',
        ]);

        /*
         * Derived from the audit log rather than a column on `users`. The panel already records
         * every successful sign-in with its IP and keeps those rows forever
         * ({@see AuditEvent::retention()}), so a column would be a second, weaker copy of a fact
         * already stored — weaker because it cannot say where the login came from without a second
         * column, and because nothing would backfill it for accounts that signed in before it
         * existed.
         *
         * An admin's "Sign in as" is recorded with the admin's id and isn't the customer's visit.
         */
        $lastLogin = AuditLog::query()
            ->where('event', '=', AuditEvent::AUTH_LOGIN_SUCCEEDED)
            ->whereMorphedTo('actor', $user)
            ->whereNull('properties->admin_id')
            ->latest('id')
            ->first(['created_at', 'ip']);

        $base = self::fromModel($user);

        $base->apiKeysCount = (int) $user->api_keys_count;
        $base->sshKeysCount = (int) $user->ssh_keys_count;
        $base->passkeysCount = (int) $user->passkeys_count;
        $base->oauthConnectionsCount = (int) $user->oauth_connections_count;
        // Fortify's check, not `two_factor_secret !== null`: with confirmation required, a setup
        // the user abandoned halfway has a secret and is not enabled.
        $base->twoFactorEnabled = $user->hasEnabledTwoFactorAuthentication();
        $base->lastLoginAt = $lastLogin?->created_at;
        $base->lastLoginIp = $lastLogin?->ip;
        $base->resources = UserResourcesData::forUser($user);
        $base->inviteExpiresAt = $user->invite?->expires_at;

        return $base;
    }
}
