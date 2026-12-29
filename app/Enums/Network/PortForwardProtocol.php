<?php

namespace App\Enums\Network;

enum PortForwardProtocol: string
{
    case TCP = 'tcp';
    case UDP = 'udp';
    case BOTH = 'both';

    /**
     * The transport protocols a forward covers.
     *
     * @return list<self>
     */
    public function transports(): array
    {
        return match ($this) {
            self::BOTH => [self::TCP, self::UDP],
            default => [$this],
        };
    }

    public function overlaps(self $other): bool
    {
        return array_intersect(
            array_map(fn (self $p): string => $p->value, $this->transports()),
            array_map(fn (self $p): string => $p->value, $other->transports()),
        ) !== [];
    }
}
