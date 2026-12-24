<?php

namespace App\Actions\Ipam;

use App\Data\Ipam\GeneratedAddressesData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Network\AddressVersion;
use App\Models\AddressBlock;
use Illuminate\Support\Facades\DB;

class GenerateAddressesAction
{
    /** Creates the row of every address the block has none for yet, 65,536 at most. */
    public function execute(AddressBlock $addressBlock): GeneratedAddressesData
    {
        // Sparse blocks (large v4 / any v6) are not pre-materialized — the allocator mints their
        // addresses on demand — so there is nothing to generate here.
        if ($addressBlock->isSparse()) {
            return new GeneratedAddressesData(
                createdCount: 0,
                remaining: 0,
                isComplete: true,
                sparse: true,
            );
        }

        // Network / broadcast / gateway are materialized but auto-reserved so they're never
        // allocated. One statement, as a row at a time takes a /16 past the request's time limit.
        $created = DB::affectingStatement(
            'INSERT INTO addresses (address_block_id, ip, prefix_length, state, state_reason)
             SELECT ?, unit.ip, ?,
                    CASE WHEN unit.ip = ANY (?::inet[]) THEN ? ELSE ? END,
                    CASE WHEN unit.ip = ANY (?::inet[]) THEN ? END
             FROM unnest(?::inet[]) AS unit(ip)
             ON CONFLICT (address_block_id, ip) DO NOTHING',
            [
                $addressBlock->id,
                $addressBlock->addressPrefixLength(),
                $system = $this->inetArray($addressBlock->systemReservedAddresses()),
                AddressState::Reserved->value,
                AddressState::Available->value,
                $system,
                AddressStateReason::System->value,
                $this->inetArray($this->units($addressBlock)),
            ],
        );

        return new GeneratedAddressesData(
            createdCount: $created,
            remaining: 0,
            isComplete: true,
        );
    }

    /** @return list<string> every address the block hands out */
    private function units(AddressBlock $addressBlock): array
    {
        $fromPrefix = $addressBlock->prefix_length_from;
        $toPrefix = $addressBlock->prefix_length_to;
        $baseIp = $addressBlock->base_ip;

        return $addressBlock->version === AddressVersion::IPv4
            ? $this->calculateIPv4Subnets($baseIp, $fromPrefix, $toPrefix)
            : $this->calculateIPv6Subnets($baseIp, $fromPrefix, $toPrefix);
    }

    /** @param  list<string>  $ips */
    private function inetArray(array $ips): string
    {
        return '{'.implode(',', $ips).'}';
    }

    private function calculateIPv4Subnets(string $baseIp, int $fromPrefix, int $toPrefix): array
    {
        $baseAddr = ip2long($baseIp);
        $baseMask = ~((1 << (32 - $fromPrefix)) - 1);
        $networkAddr = $baseAddr & $baseMask;
        $hostBits = 32 - $toPrefix;
        $subnetIncrement = 1 << $hostBits;
        $numSubnets = 1 << ($toPrefix - $fromPrefix);
        $addresses = [];
        for ($i = 0; $i < $numSubnets; $i++) {
            $subnetAddr = $networkAddr + ($i * $subnetIncrement);
            $addresses[] = long2ip($subnetAddr);
        }

        return $addresses;
    }

    private function calculateIPv6Subnets(string $baseIp, int $fromPrefix, int $toPrefix): array
    {
        $binaryIp = inet_pton($baseIp);
        if ($binaryIp === false) {
            throw new \InvalidArgumentException('Invalid IPv6 address');
        }
        $binaryIp = $this->applyIpv6Mask($binaryIp, $fromPrefix);
        $bitDiff = $toPrefix - $fromPrefix;
        // Dense v6 blocks are bounded by AddressBlock::DENSE_MAX_HOST_BITS (isSparse() already
        // returned early for anything larger), so this loop is capped at 2^16 iterations.
        $numSubnets = 1 << $bitDiff;
        $addresses = [];
        for ($i = 0; $i < $numSubnets; $i++) {
            $newBinaryIp = $binaryIp;
            for ($bit = 0; $bit < $bitDiff; $bit++) {
                $bytePos = intdiv($fromPrefix + $bit, 8);
                $bitPos = ($fromPrefix + $bit) % 8;
                if (($i >> $bit) & 1) {
                    $newBinaryIp[$bytePos] = chr(ord($newBinaryIp[$bytePos]) | (1 << (7 - $bitPos)));
                } else {
                    $newBinaryIp[$bytePos] = chr(ord($newBinaryIp[$bytePos]) & ~(1 << (7 - $bitPos)));
                }
            }
            $addresses[] = inet_ntop($newBinaryIp);
        }

        return $addresses;
    }

    private function applyIpv6Mask(string $binaryIp, int $prefixLength): string
    {
        $result = $binaryIp;
        for ($i = 0; $i < 16; $i++) {
            $bitPos = $i * 8;
            if ($bitPos >= $prefixLength) {
                $result[$i] = chr(0);
            } elseif ($bitPos + 8 > $prefixLength) {
                $bitsToKeep = $prefixLength - $bitPos;
                $mask = ~((1 << (8 - $bitsToKeep)) - 1) & 0xFF;
                $result[$i] = chr(ord($result[$i]) & $mask);
            }
        }

        return $result;
    }
}
