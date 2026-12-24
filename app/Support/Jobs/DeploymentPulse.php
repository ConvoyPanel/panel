<?php

namespace App\Support\Jobs;

use Illuminate\Support\Facades\Cache;

/**
 * Whether a deployment still has jobs. Every run of one leaves a mark that
 * outlives the longest wait between two runs, so without a mark the chain is
 * gone, such as after Redis lost its queue. That loses the mark as well.
 */
final class DeploymentPulse
{
    private const MINUTES = 15;

    public static function beat(int $deploymentId): void
    {
        Cache::put(self::key($deploymentId), true, now()->addMinutes(self::MINUTES));
    }

    public static function isBeating(int $deploymentId): bool
    {
        return Cache::has(self::key($deploymentId));
    }

    private static function key(int $deploymentId): string
    {
        return "deployment:{$deploymentId}:pulse";
    }
}
