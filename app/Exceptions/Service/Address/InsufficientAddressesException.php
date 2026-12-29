<?php

namespace App\Exceptions\Service\Address;

use App\Enums\Network\AddressVersion;
use App\Exceptions\HasErrorCode;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Support\NameList;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class InsufficientAddressesException extends ConflictHttpException implements HasErrorCode
{
    /** No pool on the server's network holds addresses of this version at all. */
    public static function noPool(NetworkInterface $interface, AddressVersion $version): self
    {
        return new self(__('No pool attached to :interface on :node has :version addresses.', [
            'interface' => $interface->name,
            'node' => $interface->node->name,
            'version' => self::label($version),
        ]));
    }

    /**
     * @param  Collection<int, AddressBlockGroup>  $pools
     * @param  Collection<int, AddressBlock>  $blocks  the pools' blocks of this version
     */
    public static function poolsFull(Collection $pools, Collection $blocks, AddressVersion $version, int $asked, int $free): self
    {
        $names = NameList::join($pools->map(fn (AddressBlockGroup $pool) => $pool->name));
        $replace = ['pools' => $names, 'version' => self::label($version), 'free' => $free, 'asked' => $asked];
        $message = $free === 0
            ? trans_choice('The pool :pools has no free :version addresses.|The pools :pools have no free :version addresses.', $pools->count(), $replace)
            : trans_choice('The pool :pools has :free of the :asked :version addresses needed.|The pools :pools have :free of the :asked :version addresses needed.', $pools->count(), $replace);

        // From before a block got its addresses when it was added.
        $missing = $blocks->first(fn (AddressBlock $block): bool => ! $block->isSparse() && $block->addresses()->count() < $block->totalUnits());

        if ($missing !== null) {
            $message .= ' '.__('Not every address of :block is generated. Generate the rest on its page.', ['block' => "{$missing->base_ip}/{$missing->prefix_length_from}"]);
        }

        return new self($message);
    }

    public function errorCode(): string
    {
        return 'insufficient_addresses';
    }

    private static function label(AddressVersion $version): string
    {
        return $version === AddressVersion::IPv4 ? 'IPv4' : 'IPv6';
    }
}
