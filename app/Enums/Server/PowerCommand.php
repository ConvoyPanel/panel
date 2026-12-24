<?php

namespace App\Enums\Server;

enum PowerCommand: string
{
    case RESTART = 'restart';
    case RESET = 'reset';
    case RESUME = 'resume';
    case SHUTDOWN = 'shutdown';
    case START = 'start';
    case KILL = 'kill';
    case SUSPEND = 'suspend';

    /** Whether it brings a stopped guest up. */
    public function startsGuest(): bool
    {
        return in_array($this, [self::START, self::RESTART, self::RESET, self::RESUME], true);
    }
}
