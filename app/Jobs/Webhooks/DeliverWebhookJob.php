<?php

namespace App\Jobs\Webhooks;

use App\Enums\Webhook\WebhookDeliveryStatus;
use App\Exceptions\Outbound\BlockedDestinationException;
use App\Exceptions\Outbound\UnresolvedHostException;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookSigner;
use App\Support\Outbound\DestinationGuard;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * POSTs one delivery, and tries again on a schedule when the receiver does not answer 2xx.
 *
 * Six attempts over about two and a half hours. A failure is recorded on the delivery rather
 * than thrown, so a receiver that is down does not fill the failed-jobs table, and the delivery
 * row is where an operator looks to see what went wrong.
 *
 * Each attempt is a job of its own, on a queue with its own workers (config/horizon.php), so a
 * receiver that hangs never holds up an install or a power action. One webhook gets at most
 * {@see self::CONCURRENCY} of those workers, so it doesn't hold up the other webhooks either.
 */
class DeliverWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'webhooks';

    /** Attempts before a delivery counts as failed. */
    public const ATTEMPTS = 6;

    /** Deliveries of one webhook sent at the same time. */
    private const CONCURRENCY = 2;

    /** Seconds before one that found them all taken looks again. */
    private const BUSY_WAIT = 3;

    /** Seconds to wait before attempts 2 to 6. */
    private const BACKOFF = [10, 60, 300, 1800, 7200];

    /** The longest a receiver can put the next attempt off, with Retry-After. */
    private const LONGEST_WAIT = 86400;

    /** For a worker that died during an attempt. An answer from the receiver never throws. */
    public int $tries = 3;

    public int $timeout = 30;

    /** A webhook deleted while this waited took its deliveries with it. */
    public bool $deleteWhenMissingModels = true;

    /** Which attempt of its round this is. Not in the constructor: a job queued by an older version has none. */
    public int $attempt = 1;

    /** The delivery's round when this was queued. A later redelivery makes this one obsolete. */
    public int $round = 0;

    /** Sent by hand (a test or a redelivery), so it goes out though the webhook is off. */
    public bool $byHand = false;

    public function __construct(public WebhookDelivery $delivery)
    {
        $this->round = $delivery->round;
        $this->onQueue(self::QUEUE);
    }

    public function byHand(): self
    {
        $this->byHand = true;

        return $this;
    }

    public function handle(WebhookSigner $signer, DestinationGuard $guard): void
    {
        $delivery = $this->delivery;
        $webhook = $delivery->webhook;

        if ($delivery->status === WebhookDeliveryStatus::SUCCEEDED || $delivery->round !== $this->round) {
            return;
        }

        if (! $webhook->is_enabled && ! $this->byHand) {
            $delivery->update([
                'status' => WebhookDeliveryStatus::FAILED,
                'error' => 'The webhook was disabled.',
                'next_attempt_at' => null,
            ]);

            return;
        }

        $slot = $this->claimSlot($webhook);

        if ($slot === null) {
            $this->queueAgain($this->attempt, self::BUSY_WAIT);

            return;
        }

        try {
            $retryAfter = $this->send($signer, $guard, $webhook);
        } finally {
            $slot->release();
        }

        if ($retryAfter === null) {
            $webhook->recordSuccess();

            return;
        }

        $webhook->recordFailure();

        // Sent again by hand while this attempt was waiting for its answer.
        if (WebhookDelivery::query()->whereKey($delivery->id)->value('round') !== $this->round) {
            return;
        }

        if ($this->attempt >= self::ATTEMPTS) {
            $delivery->update(['status' => WebhookDeliveryStatus::FAILED, 'next_attempt_at' => null]);

            return;
        }

        $wait = max(self::BACKOFF[$this->attempt - 1], min($retryAfter, self::LONGEST_WAIT));

        $delivery->update([
            'status' => WebhookDeliveryStatus::PENDING,
            'next_attempt_at' => CarbonImmutable::now()->addSeconds($wait),
        ]);

        $this->queueAgain($this->attempt + 1, $wait);
    }

    /** The worker died on every try, or something in the panel broke. */
    public function failed(?Throwable $exception): void
    {
        WebhookDelivery::query()
            ->whereKey($this->delivery->id)
            ->where('round', $this->round)
            ->where('status', WebhookDeliveryStatus::PENDING)
            ->update([
                'status' => WebhookDeliveryStatus::FAILED,
                'error' => "The panel couldn't send it. The panel's log has the reason.",
                'next_attempt_at' => null,
            ]);
    }

    /** Makes one attempt and records it. Returns null when it's delivered, else how many seconds the receiver asked to wait. */
    private function send(WebhookSigner $signer, DestinationGuard $guard, Webhook $webhook): ?int
    {
        $delivery = $this->delivery;
        $body = json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $delivery->attempts++;
        $delivery->next_attempt_at = null;

        try {
            $address = $guard->addressFor($webhook->url);

            $response = Http::timeout(10)
                ->connectTimeout(5)
                // A redirect would be a second destination, and the POST it was given would
                // arrive there as a GET without the event in it.
                ->withoutRedirecting()
                // Connect to the address that was just checked, whatever the name resolves to by
                // then. The name still goes in the Host header and is what TLS verifies.
                ->withOptions($address === null ? [] : ['curl' => [
                    CURLOPT_CONNECT_TO => [str_contains($address, ':') ? "::[{$address}]:" : "::{$address}:"],
                ]])
                ->withHeaders($signer->headers($webhook, $delivery, $body))
                ->withBody($body, 'application/json')
                ->post($webhook->url);

            $delivery->response_status = $response->status();
            $delivery->response_body = Str::limit($response->body(), 2000);
            $delivery->error = match (true) {
                $response->successful() => null,
                $response->redirect() => "The receiver answered {$response->status()}, a redirect, which Convoy doesn't follow. Set the webhook's URL to the final address.",
                default => "The receiver answered {$response->status()}.",
            };

            if ($response->successful()) {
                $delivery->status = WebhookDeliveryStatus::SUCCEEDED;
                $delivery->delivered_at = CarbonImmutable::now();
            }

            $delivery->save();

            return $response->successful() ? null : $this->retryAfter($response);
        } catch (ConnectionException|BlockedDestinationException|UnresolvedHostException $exception) {
            $delivery->response_status = null;
            $delivery->response_body = null;
            $delivery->error = Str::limit(str_replace($webhook->url, $webhook->displayUrl(), $exception->getMessage()), 2000);
            $delivery->save();

            return 0;
        }
    }

    /** Retry-After in seconds, which a receiver gives as a number or as a date. */
    private function retryAfter(Response $response): int
    {
        $value = trim($response->header('Retry-After'));

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $date = $value === '' ? false : strtotime($value);

        return $date === false ? 0 : max(0, $date - CarbonImmutable::now()->getTimestamp());
    }

    private function claimSlot(Webhook $webhook): ?Lock
    {
        for ($slot = 1; $slot <= self::CONCURRENCY; $slot++) {
            // Longer than an attempt can take, and short enough to free itself after a crash.
            $lock = Cache::lock("webhooks:{$webhook->id}:sending:{$slot}", $this->timeout + 5);

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    private function queueAgain(int $attempt, int $seconds): void
    {
        $job = new self($this->delivery);
        $job->attempt = $attempt;
        $job->round = $this->round;
        $job->byHand = $this->byHand;

        dispatch($job->delay($seconds));
    }
}
