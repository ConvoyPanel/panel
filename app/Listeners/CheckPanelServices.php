<?php

namespace App\Listeners;

use App\Exceptions\ServiceOutage;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Makes `/up` answer 500 while the database or Redis can't be used, which is what Docker's health
 * check and an uptime monitor ask. Without it the panel counted as healthy as long as PHP ran.
 */
class CheckPanelServices
{
    public function handle(DiagnosingHealth $event): void
    {
        try {
            DB::select('select 1');

            if ($this->usesRedis()) {
                // A write: with its disk full Redis still answers reads and pings.
                Redis::connection()->setex('health', 60, '1');
            }
        } catch (Throwable $exception) {
            throw ServiceOutage::behind($exception) ?? $exception;
        }
    }

    private function usesRedis(): bool
    {
        return in_array('redis', [
            config('queue.default'),
            config('cache.default'),
            config('session.driver'),
        ], true);
    }
}
