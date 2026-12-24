<?php

namespace App\Jobs\Webhooks;

use App\Models\AuditLog;
use App\Services\Webhooks\WebhookDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Writes the webhook deliveries of audit entries that were recorded together,
 * one for each entry, so that a change to hundreds of servers doesn't wait for
 * them.
 */
class SendBatchWebhooksJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** A second try would send the first deliveries again. */
    public int $tries = 1;

    public int $timeout = 280;

    /**
     * When the entries were recorded. Not promoted, so a payload queued before this existed reads
     * null rather than an uninitialized property (see QueuedJobSignatures).
     */
    protected ?string $recordedAt = null;

    /**
     * @param  list<int>  $auditLogIds
     */
    public function __construct(protected array $auditLogIds, ?string $recordedAt = null)
    {
        $this->recordedAt = $recordedAt;
    }

    public function handle(WebhookDispatcher $webhooks): void
    {
        $at = $this->recordedAt === null ? null : CarbonImmutable::parse($this->recordedAt);

        AuditLog::query()
            ->whereKey($this->auditLogIds)
            ->with(['actor', 'subject'])
            ->orderBy('id')
            ->get()
            ->each(fn (AuditLog $log) => $webhooks->batchedAuditRecorded($log, $at));
    }
}
