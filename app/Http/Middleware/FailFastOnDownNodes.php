<?php

namespace App\Http\Middleware;

use App\Services\Nodes\NodeReachability;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Web requests don't wait for a node that is known to be down. */
class FailFastOnDownNodes
{
    public function __construct(private NodeReachability $reachability) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->reachability->failFast();

        try {
            return $next($request);
        } finally {
            $this->reachability->failFast(false);
        }
    }
}
