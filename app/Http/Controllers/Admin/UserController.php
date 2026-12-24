<?php

namespace App\Http\Controllers\Admin;

use App\Data\Auth\SSOTokenData;
use App\Data\PaginationMeta;
use App\Data\User\UserData;
use App\Data\User\UserInviteData;
use App\Enums\Audit\AuditEvent;
use App\Enums\User\UserType;
use App\Exceptions\Http\RefusedException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Users\CreateSignInLinkRequest;
use App\Http\Requests\Admin\Users\StoreUserRequest;
use App\Http\Requests\Admin\Users\UpdateUserRequest;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersUserWildcard;
use App\Models\Server;
use App\Models\Sorts\SortsByExpression;
use App\Models\User;
use App\Notifications\UserInvited;
use App\Services\Auth\SessionRevocationService;
use App\Services\Auth\StaffSession;
use App\Services\Mail\MailConfigurator;
use App\Services\Users\UserDeletionService;
use App\Services\Users\UserInviteService;
use App\Services\Users\UserSuspensionService;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;

class UserController
{
    private const ROLE_ORDER = "(select case when is_superadmin then 'a ' else 'b ' end || admin_roles.name from admin_roles where admin_roles.id = users.admin_role_id)";

    public function __construct(
        private UserDeletionService $userDeletion,
        private UserInviteService $invites,
        private MailConfigurator $mail,
        private SessionRevocationService $sessions,
        private UserSuspensionService $suspension,
    ) {}

    public function index(Request $request)
    {
        $users = QueryBuilder::for(User::query())
            ->with('adminRole')
            ->withCount(['servers'])
            ->allowedFilters(
                [
                    AllowedFilter::custom('id', FiltersExactTyped::bigint()),
                    'name',
                    // Stored lowercase, so matched lowercase.
                    AllowedFilter::callback('email', fn ($query, $value) => $query->whereIn(
                        'email',
                        array_map(fn ($email) => mb_strtolower(trim((string) $email)), (array) $value),
                    )),
                    AllowedFilter::exact('externalId', 'external_id'),
                    AllowedFilter::exact('external_id'),
                    // Guests are provisioned by a customer sharing a server rather than by the
                    // operator, and conflating the two is exactly what this filter exists to
                    // prevent. `admin_role_id` filters staff the same way.
                    AllowedFilter::exact('type'),
                    AllowedFilter::custom('adminRoleId', FiltersExactTyped::bigint(), 'admin_role_id'),
                    AllowedFilter::custom('*', new FiltersUserWildcard),
                ],
            )
            // The admin list is sortable by every column it shows. Sorts are named after the
            // response's camelCase properties, since the table sends the column it sorted by.
            ->allowedSorts([
                'id',
                SortsByExpression::text('name', 'users.name'),
                SortsByExpression::text('email', 'users.email'),
                // The Role column: Superadmin first, then the roles by name.
                SortsByExpression::text('isRootAdmin', self::ROLE_ORDER),
                SortsByExpression::text('adminRoleId', self::ROLE_ORDER),
                SortsByExpression::named('type', 'users.type'),
                SortsByExpression::named('serversCount', 'servers_count'),
                SortsByExpression::named('createdAt', 'users.created_at'),
            ])
            ->defaultSort(SortsByExpression::text('name', 'users.name'))
            ->paginate(PerPage::from($request))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($users, UserData::class);
    }

    /**
     * The whole account, for the detail page: counts, credential inventory, last sign-in and the
     * resources it holds across the fleet. The list endpoint stays lean — none of this is worth
     * computing fifty times a page.
     */
    public function show(User $user)
    {
        return UserData::detail($user);
    }

    public function store(StoreUserRequest $request)
    {
        $password = $request->input('password');
        $invited = $password === null || $password === '';
        $roleId = $request->resolvedAdminRoleId();

        $request->authorizeRoleGrant($roleId);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'external_id' => $request->input('external_id'),
            // An invited account still needs a value in a NOT NULL column, so it gets 64 random
            // characters nobody has ever seen. It is not a password anyone can use — the account
            // is unreachable until the invite is redeemed, which is the intended state.
            'password' => $invited ? Str::random(64) : $password,
            'type' => $request->enum('type', UserType::class) ?? UserType::STANDARD,
            'admin_role_id' => $roleId,
        ])->loadCount(['servers']);

        Audit::record(
            AuditEvent::ADMIN_USER_CREATED,
            subject: $user,
            properties: [
                'email' => $user->email,
                'type' => $user->type->value,
                'admin_role' => $user->adminRole?->name,
                'invited' => $invited,
            ],
        );

        $data = UserData::from($user);

        return $invited
            ? response()->json(['data' => $data, 'meta' => ['invite' => $this->sendInvite($user)]], 201)
            : $data;
    }

    /**
     * Issue a fresh invite for an account that has one outstanding, or never had one.
     *
     * Separate from `store` because the reasons to reach for it come later: the link expired,
     * it went to a spam folder, or mail was not configured when the account was made and now is.
     */
    public function invite(User $user)
    {
        return ['data' => $this->sendInvite($user)];
    }

    public function revokeInvite(User $user)
    {
        $this->invites->revoke($user);

        Audit::record(AuditEvent::ADMIN_USER_INVITE_REVOKED, subject: $user);

        return response()->noContent();
    }

    /**
     * Mint a link, email it when there is a relay to email it with, and hand it back either way.
     *
     * The link is returned even on success, because mail is not proof of delivery and plenty of
     * installs have no SMTP at all. An admin who can copy the link is never blocked by a mail
     * configuration — which is what keeps this flow strictly better than emailing a password.
     */
    private function sendInvite(User $user): UserInviteData
    {
        $token = $this->invites->issue($user);
        $link = UserInviteService::url($token);
        $ttl = (int) config('invites.ttl_days');

        $emailed = $this->mail->isConfigured();

        if ($emailed) {
            $user->notify(new UserInvited($link, $ttl));
        }

        // The link itself is never recorded: it is a working credential until it is redeemed.
        Audit::record(
            AuditEvent::ADMIN_USER_INVITED,
            subject: $user,
            properties: ['emailed' => $emailed],
        );

        return new UserInviteData(
            link: $link,
            expiresAt: CarbonImmutable::now()->addDays($ttl),
            emailed: $emailed,
        );
    }

    public function update(UpdateUserRequest $request, User $user)
    {
        $roleId = $request->resolvedAdminRoleId($user);
        $type = $request->enum('type', UserType::class) ?? $user->type;

        // Changing your own role is a one-way door: the screen you would fix it from is the one
        // you just narrowed. Another admin can still do it, which is the point.
        if ($user->is($request->user()) && $roleId !== $user->admin_role_id) {
            throw RefusedException::conflict(
                'own_account',
                __('You cannot change the role on the account you are signed in as.'),
            );
        }

        // A guest exists only to hold shares. The database refuses the combination too; this is
        // what turns that into a message rather than a 500.
        if ($type === UserType::GUEST && $roleId !== null) {
            throw RefusedException::unprocessable('guest_cannot_be_admin', __('A guest account cannot hold an admin role.'));
        }

        if ($type === UserType::GUEST && $user->type !== UserType::GUEST) {
            $user->loadCount('servers');

            if ($user->servers_count > 0) {
                throw RefusedException::conflict(
                    'user_owns_servers',
                    __('This account owns servers, so it cannot be turned into a guest.'),
                );
            }
        }

        $request->authorizeRoleGrant($roleId, $user);

        DB::transaction(function () use ($request, $user, $roleId, $type) {
            $previousRole = $user->adminRole?->name;
            $previousType = $user->type;
            $roleChanged = $roleId !== $user->admin_role_id;

            // Their API tokens were minted while they held the old role, and Sanctum abilities
            // are checked against the token rather than re-derived from the account. Revoking
            // them is what keeps a narrowed role from lingering on a credential. The same goes for
            // the accounts they are in with "Sign in as".
            if ($roleChanged && $user->admin_role_id !== null) {
                $user->tokens()->delete();
                $this->sessions->endStaffSessions($user);
            }

            $user->update([
                // Left alone unless sent.
                ...$request->safe()->only(['name', 'email', 'external_id']),
                'type' => $type,
                'admin_role_id' => $roleId,
                ...(is_null($request->password) ? [] : ['password' => $request->password]),
            ]);

            $changed = array_filter([
                'email' => $user->wasChanged('email') ? $user->email : null,
                'name' => $user->wasChanged('name') ? $user->name : null,
                'password_changed' => $user->wasChanged('password') ?: null,
            ], fn ($value) => $value !== null);

            // A reset is often done because the account is thought compromised, so it signs the
            // account out everywhere and deletes its API keys: whoever had the password could
            // have made one.
            if (isset($changed['password_changed'])) {
                if ($request->user()->is($user) && $request->hasSession()) {
                    // An admin changing their own password, which keeps the tab they did it in
                    // and their keys, as it does on the account page. Through an application
                    // token there is no such tab.
                    $this->sessions->revokeOtherSessionsForUser($user, $request->session()->getId());
                    $this->sessions->keepAfterPasswordChange($user, $request->session());
                } else {
                    $this->sessions->revokeAllForUser($user);
                    $user->apiKeys()->delete();
                }
            }

            $user->unsetRelation('adminRole');

            // Which fields moved, never their values — this covers a password reset performed on
            // someone else's account, which is exactly the kind of thing the log exists for.
            Audit::record(
                AuditEvent::ADMIN_USER_UPDATED,
                subject: $user,
                properties: $changed,
            );

            // Separate, permanently retained events: who can administer the panel and which
            // accounts are outsiders are the two questions a privilege investigation starts from,
            // and neither should be buried in a generic "user updated" row.
            if ($roleChanged) {
                Audit::record(
                    AuditEvent::ADMIN_USER_ROLE_CHANGED,
                    subject: $user,
                    properties: ['from' => $previousRole, 'to' => $user->adminRole?->name],
                );
            }

            if ($previousType !== $user->type) {
                Audit::record(
                    AuditEvent::ADMIN_USER_TYPE_CHANGED,
                    subject: $user,
                    properties: ['from' => $previousType->value, 'to' => $user->type->value],
                );
            }
        });

        $user->loadCount(['servers']);

        return UserData::from($user);
    }

    public function destroy(Request $request, User $user)
    {
        if ($user->is($request->user())) {
            throw RefusedException::conflict(
                'own_account',
                __('You cannot delete the account you are signed in as.'),
            );
        }

        $user->loadCount('servers');

        if ($user->servers_count > 0) {
            throw RefusedException::conflict(
                'user_owns_servers',
                __('The user cannot be deleted with servers still associated.'),
            );
        }

        // Captured before the delete, and recorded after it succeeds: the subject morph will not
        // resolve once the row is gone, so these properties and actor_label are the whole record.
        $properties = ['name' => $user->name, 'email' => $user->email];

        $this->userDeletion->delete($user);

        Audit::record(AuditEvent::ADMIN_USER_DELETED, subject: $user, properties: $properties);

        return response()->noContent();
    }

    /**
     * Suspend the account and the servers it owns. Answers with the account and the servers
     * whose node didn't take the suspension, which are still running.
     *
     * @response array{data: UserData, meta: array{failed_servers: list<array{id: int, uuid: string, name: string}>}}
     */
    public function suspend(Request $request, User $user)
    {
        if ($user->is($request->user())) {
            throw RefusedException::conflict('own_account', __('You cannot suspend the account you are signed in as.'));
        }

        $failed = $this->suspension->suspend($user, $request->user() instanceof User ? $request->user() : null);

        Audit::record(
            AuditEvent::ADMIN_USER_SUSPENDED,
            subject: $user,
            properties: array_filter(['failed_servers' => count($failed) ?: null]),
        );

        return $this->suspensionResult($user, $failed);
    }

    /** @response array{data: UserData, meta: array{failed_servers: list<array{id: int, uuid: string, name: string}>}} */
    public function unsuspend(User $user)
    {
        $failed = $this->suspension->unsuspend($user);

        Audit::record(
            AuditEvent::ADMIN_USER_UNSUSPENDED,
            subject: $user,
            properties: array_filter(['failed_servers' => count($failed) ?: null]),
        );

        return $this->suspensionResult($user, $failed);
    }

    /** @param  list<Server>  $failed */
    private function suspensionResult(User $user, array $failed)
    {
        $user->loadCount(['servers']);

        // 200 rather than the 201 a Data object answers a POST with: nothing is created.
        return response()->json([
            'data' => UserData::from($user),
            'meta' => [
                'failed_servers' => array_map(
                    fn (Server $server) => ['id' => $server->id, 'uuid' => $server->uuid, 'name' => $server->name],
                    $failed,
                ),
            ],
        ]);
    }

    public function getSSOToken(CreateSignInLinkRequest $request, User $user, StaffSession $staffSession)
    {
        // A guest is not a customer of the provider, so there is no billing session for this link
        // to land in. Minting one would put an operator inside an account that exists only because
        // somebody else shared a server.
        if ($user->isGuest()) {
            throw RefusedException::conflict('user_is_guest', __('A guest account cannot be signed in to.'));
        }

        if ($user->isSuspended()) {
            throw RefusedException::conflict('user_suspended', __('A suspended account cannot be signed in to.'));
        }

        $admin = $request->user();

        // A single-use, expiring Laravel signed URL — the integration redirects the browser
        // straight to it. The `nonce` is consumed on first use (see Auth\SsoController) so a
        // captured link cannot be replayed within its short lifetime.
        $link = URL::temporarySignedRoute(
            'auth.sso.consume',
            CarbonImmutable::now()->addSeconds(config('sso.link_ttl')),
            array_filter([
                'uuid' => $user->uuid,
                'nonce' => Str::random(40),
                'redirect' => $request->validated('redirect'),
                // From "Sign in as". A link the integration asks for is the customer's own way in.
                'admin' => $admin instanceof User ? ($staffSession->staff($admin) ?? $admin)->id : null,
            ]),
        );

        // Admin-only in the catalog: this mints a link that logs the admin in as the user, and
        // the fact of it should not surface in that user's own feed. The link itself is never
        // recorded — it is a working credential until it is consumed.
        Audit::record(AuditEvent::ADMIN_USER_SSO_TOKEN_GENERATED, subject: $user);

        $response = (new SSOTokenData(userId: $user->id, link: $link))->toResponse($request);

        // It works once, so an idempotency key must not bring it back (see HandleIdempotencyKeys).
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
