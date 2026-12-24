<?php

namespace App\Notifications;

use App\Services\Mail\MailConfigurator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the old address of an account that it has another one now, for the same reason as
 * {@see PasswordChanged}. No link to reset the password: it would go to the new address.
 */
class EmailChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private string $email, private ?string $ipAddress = null) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return app(MailConfigurator::class)->isConfigured() ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Your email was changed'))
            ->view(['html' => 'mail.email-changed', 'text' => 'mail-text.email-changed'], [
                'email' => $this->email,
                'ipAddress' => $this->ipAddress,
            ]);
    }
}
