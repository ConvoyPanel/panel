<?php

namespace App\Console\Commands\User;

use App\Actions\Auth\DisableAuthenticator;
use App\Enums\Audit\AuditEvent;
use App\Enums\User\UserType;
use App\Facades\Audit;
use App\Models\SystemActor;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Services\Auth\SessionRevocationService;
use App\Services\Users\UserInviteService;
use App\Support\TemporaryPassword;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

/**
 * Lets someone who is locked out sign in again: `convoy reset-access`.
 *
 * For the administrator who lost the only account, or its phone, on a panel that may not have a
 * mail server yet. Whoever can run it is root on the panel's host already.
 */
class ResetAccessCommand extends Command
{
    protected $description = 'Give an account a new temporary password.';

    protected $signature = 'users:reset-access
        {email : The account\'s email address}
        {--disable-2fa : Also turn off two-factor sign-in and remove the passkeys}
        {--admin : Also make the account a superadmin}
        {--keep-password : Leave the password as it is}';

    public function handle(
        SessionRevocationService $sessions,
        DisableAuthenticator $disableAuthenticator,
        UserInviteService $invites,
    ): int {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->components->error("No account has the email address {$email}.");
            $this->listAdministrators();

            return self::FAILURE;
        }

        if ($this->option('keep-password') && ! $this->option('disable-2fa') && ! $this->option('admin')) {
            $this->components->error('With --keep-password there is nothing to do. Add --disable-2fa or --admin.');

            return self::FAILURE;
        }

        $password = $this->option('keep-password') ? null : TemporaryPassword::generate();
        $previousRole = $user->adminRole?->name;

        DB::transaction(function () use ($user, $password, $sessions, $disableAuthenticator, $invites, $previousRole) {
            $changed = ['via' => 'cli'];

            if ($password !== null) {
                // The same as a reset by email: whoever had the old password may have made keys
                // and be signed in somewhere, and an old link would set the password once more.
                $user->update(['password' => $password]);
                $user->apiKeys()->delete();
                $invites->revoke($user);

                /** @var PasswordBroker $broker */
                $broker = Password::broker();
                $broker->deleteToken($user);

                $changed['password_changed'] = true;
            }

            if ($this->option('disable-2fa')) {
                $user->passkeys()->delete();
                $disableAuthenticator($user);
                $user->forceFill(['two_factor_recovery_codes' => null])->save();

                $changed['two_factor_disabled'] = true;
            }

            Audit::record(
                AuditEvent::ADMIN_USER_UPDATED,
                subject: $user,
                properties: $changed,
                actor: SystemActor::instance(),
            );

            if ($this->option('admin') && ! $user->is_root_admin) {
                // A guest can't hold a role.
                $user->update(['is_root_admin' => true, 'type' => UserType::STANDARD]);

                Audit::record(
                    AuditEvent::ADMIN_USER_ROLE_CHANGED,
                    subject: $user,
                    properties: ['from' => $previousRole, 'to' => $user->adminRole()->value('name'), 'via' => 'cli'],
                    actor: SystemActor::instance(),
                );
            }
        });

        $sessions->revokeAllForUser($user);

        if ($password !== null) {
            $user->notify(new PasswordChanged);
            $this->line("Email     {$user->email}");
            $this->line("Password  {$password}");
            $this->newLine();
            $this->line('Change it after signing in. The account was signed out everywhere, and its API keys were deleted.');
        }

        if ($this->option('disable-2fa')) {
            $this->line('Two-factor sign-in is off, and the passkeys are removed.');
        } elseif ($user->two_factor_confirmed_at !== null || $user->passkeys()->exists()) {
            $this->line('Signing in still asks for the second factor. Add --disable-2fa if that is lost too.');
        }

        if ($this->option('admin')) {
            $this->line("{$user->email} is a superadmin.");
        }

        if ($user->suspended_at !== null) {
            $this->components->warn('The account is suspended, so it can\'t sign in until an administrator unsuspends it.');
        }

        return self::SUCCESS;
    }

    private function listAdministrators(): void
    {
        $emails = User::query()
            ->where('admin_role_id', User::superadminRoleId())
            ->orderBy('id')
            ->limit(10)
            ->pluck('email');

        $this->line($emails->isEmpty()
            ? 'There is no superadmin. Create one with \'convoy artisan users:create\'.'
            : 'Superadmins: '.$emails->join(', ', ' and '));
    }
}
