<?php

use App\Services\Servers\WindowsGuestNetworkScript;

function windowsScript(array $raw, array $nameservers = ['192.0.2.53']): ?string
{
    return WindowsGuestNetworkScript::for($raw, $nameservers);
}

it('sets each static NIC by its MAC, with the gateway and resolvers', function (): void {
    $script = windowsScript([
        'net0' => 'virtio=BC:24:11:A6:88:96,bridge=nat1',
        'ipconfig0' => 'ip=10.10.0.2/24,gw=10.10.0.1,ip6=2001:db8::2/64,gw6=2001:db8::1',
    ]);

    expect($script)
        ->toContain("\$_.MacAddress -eq 'BC-24-11-A6-88-96'")
        ->toContain('Set-NetIPInterface -InterfaceIndex $i -AddressFamily IPv4 -Dhcp Disabled')
        ->toContain("-AddressFamily IPv4 -IPAddress '10.10.0.2' -PrefixLength 24 -DefaultGateway '10.10.0.1'")
        ->toContain("-AddressFamily IPv6 -IPAddress '2001:db8::2' -PrefixLength 64 -DefaultGateway '2001:db8::1'")
        ->toContain("-ServerAddresses @('192.0.2.53')");
});

it('leaves DHCP and SLAAC NICs alone', function (): void {
    expect(windowsScript([
        'net0' => 'virtio=BC:24:11:A6:88:96,bridge=vmbr0',
        'ipconfig0' => 'ip=dhcp,ip6=auto',
    ]))->toBeNull();
});

it('skips a NIC with no cloud-init config', function (): void {
    expect(windowsScript(['net0' => 'virtio=BC:24:11:A6:88:96,bridge=vmbr0']))->toBeNull();
});

it('puts nothing in the script that is not an address', function (): void {
    expect(windowsScript([
        'net0' => 'virtio=BC:24:11:A6:88:96,bridge=nat1',
        'ipconfig0' => 'ip=10.10.0.2/24,gw=10.10.0.1',
    ], ["1.1.1.1'; Remove-Item C:\\ -Recurse; '"]))->not->toContain('Remove-Item')
        ->not->toContain('Set-DnsClientServerAddress');
});
