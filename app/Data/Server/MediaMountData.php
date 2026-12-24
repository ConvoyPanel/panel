<?php

namespace App\Data\Server;

use App\Enums\Server\MediaMountState;
use Illuminate\Http\Request;
use Spatie\LaravelData\Data;
use Symfony\Component\HttpFoundation\Response;

/** What mounting an ISO came to. */
class MediaMountData extends Data
{
    public function __construct(
        public MediaMountState $state,
    ) {}

    protected function calculateResponseStatus(Request $request): int
    {
        return $this->state === MediaMountState::COPYING ? Response::HTTP_ACCEPTED : Response::HTTP_OK;
    }
}
