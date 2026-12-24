import { type Address, AddressVersion } from '@/types/address.ts'

/** The addresses cloud-init doesn't set up: all but the primary of each version. */
export const extraAddresses = (addresses: Address[]): Address[] =>
    addresses.filter(address => address.isPrimary === false)

/**
 * What adds these addresses to the guest for good, on the interface Proxmox's
 * cloud-init config calls eth0. Netplan joins the addresses of all its files,
 * and ifupdown takes several entries for one interface.
 */
export const extraAddressCommands = (
    addresses: Address[],
    system: 'netplan' | 'ifupdown'
): string => {
    if (system === 'netplan') {
        const file = '/etc/netplan/60-more-addresses.yaml'

        return [
            `sudo tee ${file} <<'EOF'`,
            'network:',
            '  version: 2',
            '  ethernets:',
            '    eth0:',
            '      addresses:',
            ...addresses.map(
                ({ ip, prefixLength }) => `        - "${ip}/${prefixLength}"`
            ),
            'EOF',
            `sudo chmod 600 ${file}`,
            'sudo netplan apply',
        ].join('\n')
    }

    return [
        "sudo tee /etc/network/interfaces.d/60-more-addresses <<'EOF'",
        ...addresses.flatMap(({ ip, prefixLength, version }) => [
            `iface eth0 ${version === AddressVersion.IPv6 ? 'inet6' : 'inet'} static`,
            `    address ${ip}/${prefixLength}`,
        ]),
        'EOF',
        ...addresses.map(
            ({ ip, prefixLength }) =>
                `sudo ip address add ${ip}/${prefixLength} dev eth0`
        ),
    ].join('\n')
}
