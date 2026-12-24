<?php

namespace App\Notifications;

use App\Models\Server;
use App\Support\Bidi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a server's owner that it was suspended, and why when a reason was given.
 */
class ServerSuspended extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private Server $server, private ?string $reason) {}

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
            // A name with a direction override can't reverse the words after it.
            ->subject(__(':server is suspended', ['server' => Bidi::plain($this->server->name)]))
            ->view(['html' => 'mail.server-suspended', 'text' => 'mail-text.server-suspended'], [
                'name' => Bidi::isolate($notifiable->name),
                'server' => Bidi::isolate($this->server->name),
                'reason' => $this->reason === null ? null : Bidi::isolate($this->reason),
                'link' => rtrim((string) config('app.url'), '/').'/servers/'.$this->server->uuid_short,
            ]);
    }
}
