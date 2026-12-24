<?php

namespace App\Services\Users;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\User;
use App\Notifications\EmailChanged;
use App\Notifications\EmailConfirmation;
use App\Services\Mail\MailConfigurator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/**
 * Changes the email an account signs in with, at its owner's request.
 *
 * The new address only counts once the link sent to it is opened, so a typo can't lock anybody
 * out or hand the account to a stranger, who would only need to reset the password. A panel that
 * can't send mail has to take the address as it is.
 *
 * Setting a password, or an admin changing the address, drops a change that still waits
 * ({@see User::boot()}).
 */
class EmailChangeService
{
    /** How long the link works, in hours. */
    public const LINK_HOURS = 24;

    public function __construct(
        private AccountPolicyResolver $policy,
        private MailConfigurator $mail,
    ) {}

    public function needsConfirmation(): bool
    {
        return $this->mail->isConfigured();
    }

    public function request(User $user, string $email, ?string $ip): void
    {
        if ($email === $user->email) {
            // Back to the address it has: whatever was waiting isn't wanted any more.
            $this->store($user, null);

            return;
        }

        if (! $this->needsConfirmation()) {
            $this->apply($user, $email, $ip);

            return;
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = CarbonImmutable::now()->addHours(self::LINK_HOURS);
        $this->store($user, $email, $token, $expiresAt);

        Notification::route('mail', $email)->notify(
            (new EmailConfirmation($email, $token, $expiresAt))->locale($user->preferredLocale()),
        );

        Audit::record(
            AuditEvent::ACCOUNT_EMAIL_CHANGE_REQUESTED,
            subject: $user,
            properties: ['email' => $email],
        );
    }

    /**
     * Opens the link. Whoever does needn't be signed in: having the link proves the address, and
     * the request behind it was made by the account.
     *
     * @return ?string The account's new address. Null when the link doesn't work any more.
     */
    public function confirm(string $token, ?string $ip): ?string
    {
        $user = User::query()
            ->where('pending_email_token', hash('sha256', $token))
            ->where('pending_email_expires_at', '>', now())
            ->first();

        // Asked again: the operator may have stopped customers from changing it, or suspended the
        // account, while the email sat in an inbox. Somebody else may have the address by now.
        if ($user === null
            || $user->isSuspended()
            || ! $this->policy->for($user)->canChangeEmail
            || User::query()->where('email', $user->pending_email)->exists()) {
            return null;
        }

        $this->apply($user, $user->pending_email, $ip);

        return $user->email;
    }

    private function apply(User $user, string $email, ?string $ip): void
    {
        $previous = $user->email;

        $user->update(['email' => $email]);

        Notification::route('mail', $previous)->notify(
            (new EmailChanged($email, $ip))->locale($user->preferredLocale()),
        );

        Audit::record(
            AuditEvent::ACCOUNT_PROFILE_UPDATED,
            subject: $user,
            properties: ['changed' => ['email']],
            actor: $user,
        );
    }

    private function store(
        User $user,
        ?string $email,
        #[\SensitiveParameter] ?string $token = null,
        ?CarbonImmutable $expiresAt = null,
    ): void {
        $user->forceFill([
            'pending_email' => $email,
            'pending_email_token' => $token === null ? null : hash('sha256', $token),
            'pending_email_expires_at' => $expiresAt,
        ])->save();
    }
}
