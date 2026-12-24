<?php

namespace App\Jobs\Middleware;

use App\Enums\Server\ServerFlagReason;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Service\Server\ServerFlaggedException;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Ends a job that brings a VM up to date when the VM at the server's VMID isn't the server's.
 * There is nothing to bring up to date then, and trying again, or listing the job as failed each
 * time, wouldn't tell an administrator more than the server's flag does.
 */
class LeaveReplacedGuest
{
    public function handle(object $job, Closure $next): void
    {
        try {
            $next($job);
        } catch (ServerFlaggedException $e) {
            // Refused for the flag, before anything asked the node again.
            if ($e->reason !== ServerFlagReason::IDENTITY_MISMATCH) {
                throw $e;
            }
        } catch (GuestIdentityException $e) {
            Log::info('Left a VM alone that is not the server\'s.', ['job' => $job::class, 'vmid' => $e->vmid]);
        }
    }
}
