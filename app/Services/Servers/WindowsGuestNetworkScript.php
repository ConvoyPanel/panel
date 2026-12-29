<?php

namespace App\Services\Servers;

use App\Data\Server\Proxmox\Config\CloudinitConfigData;
use App\Data\Server\Proxmox\Config\IpConfigData;
use App\Data\Server\Proxmox\Config\NetworkDeviceData;

use function filter_var;
use function implode;
use function preg_match;
use function str_replace;
use function strtoupper;

/**
 * The PowerShell that gives a Windows guest the static addresses in its cloud-init config, for the
 * guest agent to run before cloudbase-init gets to it.
 *
 * It is what cloudbase-init does with the network part of the config drive: each NIC with an
 * `ipconfig`, found by its MAC, gets that address, gateway and the resolvers Proxmox would write.
 * A NIC on DHCP or SLAAC is left alone. Every value is checked before it goes in the script.
 */
final class WindowsGuestNetworkScript
{
    /**
     * @param  array<string, mixed>  $config  the VM's config, as Proxmox returns it
     * @param  list<string>  $nameservers
     * @return ?string null when no NIC has a static address
     */
    public static function for(array $config, array $nameservers): ?string
    {
        $ipConfigs = CloudinitConfigData::fromRaw($config)->ipConfigs;
        $dns = array_values(array_filter($nameservers, fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
        $blocks = [];

        foreach (NetworkDeviceData::fromRaw($config) as $device) {
            $ipConfig = $ipConfigs->get($device->id);

            if (! $ipConfig instanceof IpConfigData || ! self::isMac($device->macAddress)) {
                continue;
            }

            $families = array_filter([
                self::family('IPv4', $ipConfig->ip, $ipConfig->gateway, FILTER_FLAG_IPV4, '0.0.0.0/0'),
                self::family('IPv6', $ipConfig->ip6, $ipConfig->gateway6, FILTER_FLAG_IPV6, '::/0'),
            ]);

            if ($families === []) {
                continue;
            }

            $mac = str_replace(':', '-', strtoupper((string) $device->macAddress));
            $lines = [
                "\$n = Get-NetAdapter | Where-Object { \$_.MacAddress -eq '{$mac}' }",
                "if (-not \$n) { throw 'No adapter has the MAC address {$mac}' }",
                '$i = $n.ifIndex',
                ...$families,
            ];

            if ($dns !== []) {
                $lines[] = 'Set-DnsClientServerAddress -InterfaceIndex $i -ServerAddresses @('.implode(',', array_map(fn ($ip): string => "'{$ip}'", $dns)).')';
            }

            $blocks[] = implode("\n", $lines);
        }

        if ($blocks === []) {
            return null;
        }

        return "\$ErrorActionPreference = 'Stop'\n".implode("\n", $blocks);
    }

    private static function family(string $family, ?string $cidr, ?string $gateway, int $flag, string $defaultRoute): ?string
    {
        if ($cidr === null || ! preg_match('#^([^/]+)/(\d{1,3})$#', $cidr, $m)) {
            return null; // dhcp, auto, or none
        }

        [, $address, $prefix] = $m;

        if (filter_var($address, FILTER_VALIDATE_IP, $flag) === false || (int) $prefix > ($family === 'IPv4' ? 32 : 128)) {
            return null;
        }

        $hasGateway = $gateway !== null && filter_var($gateway, FILTER_VALIDATE_IP, $flag) !== false;

        return implode("\n", [
            ...($family === 'IPv4' ? ['Set-NetIPInterface -InterfaceIndex $i -AddressFamily IPv4 -Dhcp Disabled'] : []),
            "Get-NetIPAddress -InterfaceIndex \$i -AddressFamily {$family} -PrefixOrigin Manual,Dhcp -ErrorAction SilentlyContinue | Remove-NetIPAddress -Confirm:\$false",
            "Get-NetRoute -InterfaceIndex \$i -DestinationPrefix '{$defaultRoute}' -ErrorAction SilentlyContinue | Remove-NetRoute -Confirm:\$false",
            "New-NetIPAddress -InterfaceIndex \$i -AddressFamily {$family} -IPAddress '{$address}' -PrefixLength {$prefix}"
                .($hasGateway ? " -DefaultGateway '{$gateway}'" : '').' | Out-Null',
        ]);
    }

    private static function isMac(?string $mac): bool
    {
        return $mac !== null && preg_match('/^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){5}$/', $mac) === 1;
    }
}
