import type { I18n, MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'

/**
 * What else people call a page, for the command menu. A `$` stands for one part
 * of the path, and the first pattern that fits is used.
 */
const keywords: [pattern: string, words: MessageDescriptor][] = [
    ['/', msg`vps, vm, virtual machine`],
    ['/account', msg`account, name, email, avatar, picture, language`],
    [
        '/account/security',
        msg`password, 2fa, two-factor, authenticator, passkey, ssh key, sessions, api token`,
    ],

    [
        '/servers/$',
        msg`power, start, stop, restart, reboot, shut down, console, status`,
    ],
    ['/servers/$/graphs', msg`cpu, memory, ram, traffic, usage, statistics`],
    ['/servers/$/activity', msg`log, history, audit`],
    ['/servers/$/backups', msg`restore, snapshot, schedule`],
    ['/servers/$/iso-library', msg`cd, dvd, media, rescue, boot, installer`],
    ['/servers/$/storage', msg`disk, boot order, space, resize`],
    [
        '/servers/$/networking',
        msg`ip, address, dns, nameserver, port, forwarding, mac, gateway`,
    ],
    ['/servers/$/firewall', msg`port, rule, allow, block, open`],
    ['/servers/$/security', msg`ssh, key, password, root, login`],
    [
        '/servers/$/rebuild',
        msg`reinstall, os, operating system, image, wipe, format`,
    ],
    ['/servers/$/sharing', msg`user, access, invite, permission, team`],

    ['/admin', msg`home, overview, status`],
    ['/admin/nodes', msg`proxmox, hypervisor, host, cluster`],
    ['/admin/relays', msg`anchor, console, tunnel`],
    ['/admin/servers', msg`vps, vm, virtual machine, guest`],
    ['/admin/ipam', msg`ip, address, subnet, block, pool, network, nat`],
    ['/admin/storage', msg`disk, datastore, space`],
    ['/admin/images', msg`template, os, operating system, windows, linux`],
    ['/admin/provisioners', msg`cloud-init, script, first boot`],
    ['/admin/isos', msg`cd, dvd, media, installer`],
    ['/admin/server-presets', msg`plan, package, size, template`],
    ['/admin/policies', msg`backup, schedule, firewall, rule, retention`],
    ['/admin/users', msg`customer, client, account, email`],
    ['/admin/roles', msg`permission, staff, administrator`],
    ['/admin/tokens', msg`key, integration, billing`],
    ['/admin/webhooks', msg`event, callback, integration`],
    ['/admin/audit-log', msg`activity, history, event`],
    ['/admin/settings', msg`configuration, options`],
    ['/admin/settings/bandwidth', msg`traffic, overage, limit, speed`],
    ['/admin/settings/nameservers', msg`dns, resolver, name server`],
    ['/admin/settings/anchor', msg`relay, console, version`],
    ['/admin/settings/account', msg`password, email, two-factor, 2fa`],
    ['/admin/settings/permissions', msg`subuser, access, invite, permission`],
    ['/admin/settings/sign-in', msg`sso, oidc, oauth, login`],
    ['/admin/settings/mail', msg`smtp, email, sender`],
    ['/admin/settings/updates', msg`version, upgrade, release`],
    ['/admin/settings/telemetry', msg`usage, report, privacy`],

    ['/admin/servers/$', msg`status, node, usage`],
    ['/admin/servers/$/disks', msg`storage, boot order, size, resize`],
    [
        '/admin/servers/$/settings',
        msg`cpu, memory, ram, disk, backup, bandwidth, owner, vlan`,
    ],
    ['/admin/servers/$/addresses', msg`ip, network, mac, gateway`],
    ['/admin/servers/$/activity', msg`log, history, audit`],

    ['/admin/nodes/$', msg`status, usage, version`],
    ['/admin/nodes/$/servers', msg`vm, vps, guest`],
    ['/admin/nodes/$/storages', msg`disk, datastore, space`],
    ['/admin/nodes/$/network', msg`bridge, interface, vlan, nat`],
    ['/admin/nodes/$/ipam', msg`ip, address, pool`],
    ['/admin/nodes/$/policies', msg`backup, schedule, firewall, rule`],
    ['/admin/nodes/$/settings', msg`token, vmid, certificate, dns, nameserver`],

    ['/admin/users/$/security', msg`password, 2fa, two-factor, passkey`],
    ['/admin/users/$/activity', msg`log, history, audit`],
]

const fits = (pattern: string, path: string) => {
    const expected = pattern.split('/')
    const parts = path.split('/')

    return (
        expected.length === parts.length &&
        expected.every((part, i) => part === '$' || part === parts[i])
    )
}

const pageKeywords = (i18n: I18n, path: string): string => {
    const words = keywords.find(([pattern]) => fits(pattern, path))?.[1]

    return words ? i18n._(words) : ''
}

export default pageKeywords
