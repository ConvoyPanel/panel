<?php

namespace App\Notifications;

use App\Data\Server\OveragePenaltyData;
use App\Models\Server;
use App\Services\Servers\ServerBandwidthNotifier;
use App\Support\Bidi;
use App\Support\ByteSize;
use App\Support\LocalizedDate;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

/**
 * Tells a server's owner that it has used 80% or all of its bandwidth for the month, how fast it
 * runs after that and until when.
 *
 * The figures are the ones at the time it was sent, not when a worker gets to it.
 */
class ServerBandwidth extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private Server $server,
        private int $level,
        private int $usage,
        private int $limit,
        private OveragePenaltyData $penalty,
        private CarbonImmutable $resetsAt,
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
        $limit = ByteSize::format($this->limit);

        return (new MailMessage)
            // A name with a direction override can't reverse the words after it.
            ->subject($this->title(Bidi::plain($this->server->name)))
            ->view(['html' => 'mail.server-bandwidth', 'text' => 'mail-text.server-bandwidth'], [
                'name' => Bidi::isolate($notifiable->name),
                'title' => $this->title(Bidi::isolate($this->server->name)),
                'text' => $this->text(Bidi::isolate($this->server->name), $limit),
                'used' => __(':used of :limit', ['used' => ByteSize::format($this->usage), 'limit' => $limit]),
                'resetsOn' => LocalizedDate::full($this->resetsAt),
                'link' => rtrim((string) config('app.url'), '/').'/servers/'.$this->server->uuid_short,
            ]);
    }

    private function title(string $server): string
    {
        return $this->isReached()
            ? __(':server used all of its bandwidth', ['server' => $server])
            : __(':server used 80% of its bandwidth', ['server' => $server]);
    }

    private function text(string $server, string $limit): string
    {
        $values = [
            'server' => $server,
            'used' => ByteSize::format($this->usage),
            'limit' => $limit,
            'date' => LocalizedDate::day($this->resetsAt),
            'rate' => $this->penalty->rate === null
                ? null
                : Number::format($this->penalty->rate / 1_000_000, maxPrecision: 1, locale: app()->getLocale()).' MB/s',
        ];

        if ($this->penalty->isDisconnect()) {
            return $this->isReached()
                ? __(':server has used its :limit and is disconnected from the network until :date.', $values)
                : __(':server has used :used of its :limit. When it reaches :limit, it is disconnected from the network until :date.', $values);
        }

        return $this->isReached()
            ? __(':server has used its :limit and now runs at :rate. On :date it returns to full speed.', $values)
            : __(':server has used :used of its :limit. When it reaches :limit, it slows down to :rate until :date.', $values);
    }

    private function isReached(): bool
    {
        return $this->level === ServerBandwidthNotifier::REACHED;
    }
}
