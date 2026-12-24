<?php

namespace App\Notifications;

use App\Services\Mail\MailConfigurator;
use App\Services\Users\PasswordResetService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Out-of-band notice that an account's password changed.
 *
 * This is the tripwire for an account takeover: an attacker who reaches the change endpoint holds
 * the session and the old password, so every in-app signal is already theirs to suppress. Mail is
 * the one channel they do not control, which is why this sends even though the change was
 * authenticated — "it was authenticated" is exactly the case worth reporting.
 */
class PasswordChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private ?string $ipAddress = null) {}

    /**
     * Nothing on a panel without a mail server, where it could only become a failed job.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return app(MailConfigurator::class)->isConfigured() ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The template leaves out the address row or the reset button when it gets null.
        return (new MailMessage)
            ->subject(__('Your :app password was changed', ['app' => config('app.name')]))
            ->view(['html' => 'mail.password-changed', 'text' => 'mail-text.password-changed'], [
                'ipAddress' => $this->ipAddress,
                'resetLink' => app(PasswordResetService::class)->isAvailableTo($notifiable)
                    ? rtrim((string) config('app.url'), '/').'/auth/forgot-password'
                    : null,
            ]);
    }
}
