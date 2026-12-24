<?php

namespace App\Notifications;

use App\Support\LocalizedDate;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Asks whoever has a new address to confirm it for the account that entered it.
 *
 * Says nothing about the account: with a typo in the address, this goes to a stranger.
 */
class EmailConfirmation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private string $email,
        #[\SensitiveParameter]
        private string $token,
        private CarbonInterface $expiresAt,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Confirm your new email'))
            ->view(['html' => 'mail.email-confirmation', 'text' => 'mail-text.email-confirmation'], [
                'email' => $this->email,
                'expiresOn' => LocalizedDate::full($this->expiresAt),
                'link' => rtrim((string) config('app.url'), '/').'/auth/confirm-email/'.$this->token,
            ]);
    }
}
