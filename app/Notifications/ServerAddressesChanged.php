<?php

namespace App\Notifications;

use App\Data\Server\Migration\AddressChangeData;
use App\Data\Server\Migration\PortChangeData;
use App\Data\Server\ServerAddressChangeData;
use App\Enums\Network\AddressVersion;
use App\Models\Server;
use App\Support\Bidi;
use App\Support\LocalizedDate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a server's owner which addresses and forwarded ports a move replaced, with the old ones
 * beside them to look for in DNS records and SSH settings.
 */
class ServerAddressesChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private Server $server, private ServerAddressChangeData $change) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $server = Bidi::isolate($this->server->name);

        return (new MailMessage)
            // A name with a direction override can't reverse the words after it.
            ->subject($this->title(Bidi::plain($this->server->name)))
            ->view(['html' => 'mail.server-addresses-changed', 'text' => 'mail-text.server-addresses-changed'], [
                'name' => Bidi::isolate($notifiable->name),
                'server' => $server,
                'title' => $this->title($server),
                'text' => $this->text($server),
                'changes' => $this->changes(),
                'link' => rtrim((string) config('app.url'), '/').'/servers/'.$this->server->uuid_short,
            ]);
    }

    private function title(string $server): string
    {
        return $this->change->addresses === []
            ? __(':server has new ports', ['server' => $server])
            : __(':server has new addresses', ['server' => $server]);
    }

    private function text(string $server): string
    {
        $values = ['server' => $server, 'date' => LocalizedDate::day($this->change->changedAt)];

        return $this->change->addresses === []
            ? __(':server was moved on :date and its forwarded ports changed.', $values)
            : __(':server was moved on :date and its addresses changed.', $values);
    }

    /**
     * The email's rows: the label, the new value, the old one and whether it's the last row. In
     * order rather than by name, since the build of the view would escape the `>` of a `=>`.
     *
     * @return list<array{string, string, string, bool}>
     */
    private function changes(): array
    {
        $rows = [
            ...array_map(fn (AddressChangeData $address): array => [
                $address->version === AddressVersion::IPv4 ? __('IPv4 address') : __('IPv6 address'),
                $address->to,
                $address->from,
            ], $this->change->addresses),
            ...array_map(fn (PortChangeData $port): array => [
                __('Forward to port :port', ['port' => $port->privatePort]),
                $port->to ?? __('Stopped working'),
                $port->from,
            ], $this->change->ports),
        ];

        return array_map(fn (array $row, int $index): array => [...$row, $index === count($rows) - 1], $rows, array_keys($rows));
    }
}
