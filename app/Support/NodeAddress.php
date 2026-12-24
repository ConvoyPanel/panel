<?php

namespace App\Support;

use App\Models\Node;

/** A node's address the way it is stored: a bare name or IP address. */
final class NodeAddress
{
    /**
     * Takes off what comes with an address copied from a browser or a config
     * file: the scheme, the path, IPv6 brackets and Anchor's own port. Another
     * port stays, for the validation to refuse.
     */
    public static function normalize(mixed $address): mixed
    {
        if (! is_string($address)) {
            return $address;
        }

        $address = (string) preg_replace(['~^https?://~i', '~[/?#].*$~s'], '', trim($address));
        $address = (string) preg_replace('/^(\[[^\]]*\]|[^:]*):'.Node::AGENT_PORT.'$/', '$1', $address);

        return preg_match('/^\[(.*)\]$/', $address, $matches) === 1 ? $matches[1] : $address;
    }
}
