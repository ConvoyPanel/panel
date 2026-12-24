<?php

namespace App\Traits\Actions;

use App\Enums\Server\ServerLifecycle;
use App\Models\Deployment;

trait ManagesDeploymentLifecycle
{
    /**
     * Prefer {@see Deployment::begin()} in the action itself. A closure in the chain gets one try,
     * so a worker lost while it runs fails a deployment that never started.
     */
    private function onStart(Deployment $deployment): callable
    {
        return fn () => $deployment->begin();
    }

    private function onComplete(Deployment $deployment): callable
    {
        return fn () => $deployment->complete();
    }

    private function onFail(Deployment $deployment, ?ServerLifecycle $lifecycle = null): callable
    {
        return fn () => $deployment->fail($lifecycle);
    }
}
