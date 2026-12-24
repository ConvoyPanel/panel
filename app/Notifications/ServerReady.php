<?php

namespace App\Notifications;

use App\Models\Server;
use App\Support\Bidi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a server's owner that its first install has finished.
 *
 * Sent the same way whether the server was created on the panel or through the API by a billing
 * module, which is what ConvoyPanel/panel#55 asked for. It carries where to reach the server, the
 * user to sign in as and a link to it in the panel. It leaves out the password, which whoever
 * created the server has, and says where to set a new one.
 */
class ServerReady extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private Server $server) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $server = $this->server->loadMissing(['primaryIPv4Address', 'primaryIPv6Address', 'imageDefinition']);

        return (new MailMessage)
            // A name with a direction override can't reverse the words after it.
            ->subject(__(':server is ready', ['server' => Bidi::plain($server->name)]))
            ->view(['html' => 'mail.server-ready', 'text' => 'mail-text.server-ready'], [
                'name' => Bidi::isolate($notifiable->name),
                'server' => Bidi::isolate($server->name),
                'hostname' => $server->hostname,
                'ipv4' => $server->primaryIPv4Address?->ip,
                'ipv6' => $server->primaryIPv6Address?->ip,
                'user' => $server->imageDefinition?->loginAccount(),
                'link' => rtrim((string) config('app.url'), '/').'/servers/'.$server->uuid_short,
            ]);
    }
}
