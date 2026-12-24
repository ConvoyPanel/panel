<?php

namespace App\Jobs\Webhooks;

use App\Models\AuditLog;
use App\Services\Webhooks\WebhookDispatcher;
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
     * @param  list<int>  $auditLogIds
     */
    public function __construct(protected array $auditLogIds) {}

    public function handle(WebhookDispatcher $webhooks): void
    {
        AuditLog::query()
            ->whereKey($this->auditLogIds)
            ->with(['actor', 'subject'])
            ->orderBy('id')
            ->get()
            ->each(fn (AuditLog $log) => $webhooks->auditRecorded($log));
    }
}
