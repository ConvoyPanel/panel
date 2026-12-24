<?php

namespace App\Data\Admin\Overview;

use Spatie\LaravelData\Data;

/** Which of the first steps on a new panel are done. */
class SetupData extends Data
{
    public function __construct(
        public bool $hasNode,
        public bool $hasAddresses,
        public bool $hasImage,
        public bool $hasMail,
        /** An admin chose to go without mail. */
        public bool $isMailSkipped,
        public bool $hasServer,
    ) {}

    public function isFinished(): bool
    {
        return $this->hasNode && $this->hasAddresses && $this->hasImage
            && ($this->hasMail || $this->isMailSkipped) && $this->hasServer;
    }
}
