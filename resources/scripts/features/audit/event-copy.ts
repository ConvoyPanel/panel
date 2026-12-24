/**
 * The wording for every audit event.
 *
 * The backend stores only the event key and a properties bag, so all user-facing phrasing lives
 * here and can be reworded — or translated — without a migration. See docs/audit-log-plan.md.
 *
 * The map is typed `Record<App.Enums.Audit.AuditEvent, …>`, and that enum is generated from the
 * PHP catalog. Adding a case in PHP without adding wording here is therefore a **type error**, not
 * a row that silently renders as a raw dotted key.
 */
import {
    fieldLabel,
    pendingChangeLabel,
    valueLabel,
} from '@/features/audit/value-labels.ts'
import { isolate } from '@/utils/bidi.ts'
import { formatAmount } from '@/utils/format.ts'
import { joinList, listSeparator } from '@/utils/list.ts'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg, plural, t } from '@lingui/core/macro'
import byteSize from 'byte-size'

type AuditEvent = App.Enums.Audit.AuditEvent

export type AuditProperties = Record<string, unknown>

export interface AuditEventCopy {
    /** The whole sentence, actor included: "Eric started the server". */
    sentence: MessageDescriptor
    /**
     * A short qualifier shown beside the sentence, or null when this entry has
     * nothing worth adding. Falls back to {@link defaultDetail}.
     */
    detail?: (properties: AuditProperties) => string | null
}

/** Names the placeholder in every sentence. The row fills in who acted. */
const actor = ''

/**
 * First present, non-empty value among `keys`, rendered as a string. Text is
 * isolated: it is often a name someone typed, and `from → to` would otherwise
 * let one name reorder the rest of the line.
 */
const pick = (
    properties: AuditProperties,
    ...keys: string[]
): string | null => {
    for (const key of keys) {
        const value = properties[key]

        if (typeof value === 'string' && value !== '') return isolate(value)
        if (typeof value === 'number') return String(value)
    }

    return null
}

/**
 * What most events want: whatever human-readable identifier they happened to record. Events with
 * something better to say override `detail` below.
 */
const defaultDetail = (properties: AuditProperties): string | null =>
    pick(
        properties,
        'name',
        'image',
        'backup',
        'iso',
        'address',
        'base_ip',
        'short_code',
        'hostname',
        'provider',
        'node'
    )

/** "changed email and name" — the field list an update event records. */
const changedFields = (properties: AuditProperties): string | null => {
    const changed = properties.changed

    if (!Array.isArray(changed) || changed.length === 0) return null

    return joinList(changed.map(field => fieldLabel(String(field))))
}

const powerDetail = (properties: AuditProperties): string | null => {
    const command = valueLabel('command', properties.command)

    return command && properties.failed === true
        ? t`${command}, failed`
        : command
}

/** A size stored in bytes, "2 GiB". */
const size = (properties: AuditProperties, key: string): string | null => {
    const value = properties[key]

    return typeof value === 'number'
        ? byteSize(value, { units: 'iec' }).toString()
        : null
}

/** "1.6 TiB of 2 TiB" */
const usageOfLimit = ({
    bandwidth_usage: usage,
    bandwidth_limit: limit,
}: AuditProperties): string | null => {
    if (typeof usage !== 'number' || typeof limit !== 'number') return null

    const [used, total] = [formatAmount(usage), formatAmount(limit)]

    return t`${used} of ${total}`
}

/** A recorded list of names, isolated like any other text. */
const names = (properties: AuditProperties, key: string): string | null => {
    const value = properties[key]

    return Array.isArray(value) && value.length > 0
        ? value.map(name => isolate(String(name))).join(listSeparator())
        : null
}

/** What a move gave the server instead of what it had. */
const newAddresses = ({ addresses, ports }: AuditProperties): string | null =>
    [addresses, ports]
        .flatMap(list => (Array.isArray(list) ? list : []))
        .map(change => pick(change as AuditProperties, 'to'))
        .filter(Boolean)
        .join(listSeparator()) || null

const sessionCount = ({ count }: AuditProperties): string | null =>
    typeof count === 'number'
        ? plural(count, { one: '# session', other: '# sessions' })
        : null

const onOff = (on: boolean): string => (on ? t`on` : t`off`)

export const AUDIT_EVENT_COPY: Record<AuditEvent, AuditEventCopy> = {
    // Authentication
    'auth.login.succeeded': {
        sentence: msg`${actor} signed in`,
        detail: () => null,
    },
    'auth.login.failed': {
        sentence: msg`${actor} failed to sign in`,
        detail: p => pick(p, 'email'),
    },
    'auth.logout': { sentence: msg`${actor} signed out`, detail: () => null },
    'auth.invite.accepted': {
        sentence: msg`${actor} accepted their invitation`,
    },
    'auth.password-reset.requested': {
        sentence: msg`${actor} asked for a password reset link`,
        detail: p => pick(p, 'ip'),
    },
    'auth.password-reset.completed': {
        sentence: msg`${actor} reset their password`,
        detail: p => pick(p, 'ip'),
    },

    // Account and credentials
    'account.profile.updated': {
        sentence: msg`${actor} updated their profile`,
        detail: changedFields,
    },
    'account.email.change-requested': {
        sentence: msg`${actor} asked to change their email`,
        detail: p => pick(p, 'email'),
    },
    'account.avatar.updated': {
        sentence: msg`${actor} changed their profile picture`,
        detail: () => null,
    },
    'account.password.updated': {
        sentence: msg`${actor} changed their password`,
        detail: () => null,
    },
    'account.two-factor.enabled': {
        sentence: msg`${actor} started setting up two-factor authentication`,
        detail: () => null,
    },
    'account.two-factor.confirmed': {
        sentence: msg`${actor} enabled two-factor authentication`,
        detail: () => null,
    },
    'account.two-factor.disabled': {
        sentence: msg`${actor} disabled two-factor authentication`,
        detail: () => null,
    },
    'account.recovery-codes.regenerated': {
        sentence: msg`${actor} regenerated their recovery codes`,
        detail: () => null,
    },
    'account.passkey.created': { sentence: msg`${actor} added a passkey` },
    'account.passkey.renamed': {
        sentence: msg`${actor} renamed a passkey`,
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : to
        },
    },
    'account.passkey.deleted': { sentence: msg`${actor} removed a passkey` },
    'account.ssh-key.created': { sentence: msg`${actor} added an SSH key` },
    'account.ssh-key.deleted': { sentence: msg`${actor} removed an SSH key` },
    'account.api-key.created': { sentence: msg`${actor} created an API key` },
    'account.api-key.deleted': { sentence: msg`${actor} revoked an API key` },
    'account.session.revoked': {
        sentence: msg`${actor} signed out another session`,
        detail: p => pick(p, 'ip'),
    },
    'account.sessions.revoked': {
        sentence: msg`${actor} signed out every session`,
        detail: sessionCount,
    },
    'account.other-sessions.revoked': {
        sentence: msg`${actor} signed out all other sessions`,
        detail: sessionCount,
    },
    'account.oauth-connection.created': {
        sentence: msg`${actor} connected a linked account`,
    },
    'account.oauth-connection.deleted': {
        sentence: msg`${actor} disconnected a linked account`,
    },

    // Server actions
    'server.power.sent': {
        sentence: msg`${actor} sent a power command`,
        detail: powerDetail,
    },
    'server.power.start-missed': {
        sentence: msg`${actor} found the server off after its node restarted`,
        detail: () => null,
    },
    'server.reinstalled': { sentence: msg`${actor} reinstalled the server` },
    'server.reinstall-canceled': {
        sentence: msg`${actor} canceled the rebuild of the server`,
    },
    'server.installation.retried': {
        sentence: msg`${actor} retried the installation`,
        detail: () => null,
    },
    'server.renamed': { sentence: msg`${actor} renamed the server` },
    'server.console.session-created': {
        sentence: msg`${actor} opened a console session`,
        detail: p => valueLabel('console', p.type),
    },
    'server.console.display-enabled': {
        sentence: msg`${actor} enabled the display console`,
        detail: () => null,
    },
    'server.console.serial-enabled': {
        sentence: msg`${actor} enabled the serial console`,
        detail: () => null,
    },
    'server.backup.created': { sentence: msg`${actor} created a backup` },
    'server.backup.deleted': { sentence: msg`${actor} deleted a backup` },
    'server.backup.locked': { sentence: msg`${actor} locked a backup` },
    'server.backup.unlocked': { sentence: msg`${actor} unlocked a backup` },
    // Recorded when the restore is asked for, and the restore can still fail.
    'server.backup.restored': {
        sentence: msg`${actor} started restoring a backup`,
    },
    'server.backup.restore-failed': {
        sentence: msg`${actor} couldn't restore a backup`,
    },
    'server.backup-schedule.created': {
        sentence: msg`${actor} added a backup schedule`,
        detail: p => pick(p, 'schedule'),
    },
    'server.backup-schedule.updated': {
        sentence: msg`${actor} changed a backup schedule`,
        detail: p => pick(p, 'schedule'),
    },
    'server.backup-schedule.deleted': {
        sentence: msg`${actor} deleted a backup schedule`,
        detail: p => pick(p, 'schedule'),
    },
    'server.backup-policy.updated': {
        sentence: msg`${actor} changed a backup policy`,
        detail: p => pick(p, 'policy'),
    },
    'server.backup-policy.reset': {
        sentence: msg`${actor} reset a backup policy`,
        detail: p => pick(p, 'policy'),
    },
    'server.firewall.options-updated': {
        sentence: msg`${actor} changed the firewall policy`,
        detail: p => {
            const inbound = valueLabel('firewall', p.inbound_policy)
            const outbound = valueLabel('firewall', p.outbound_policy)

            return inbound && outbound
                ? t`inbound ${inbound}, outbound ${outbound}`
                : null
        },
    },
    'server.firewall.rule-created': {
        sentence: msg`${actor} added a firewall rule`,
        detail: p => pick(p, 'macro', 'destination_port', 'protocol'),
    },
    'server.firewall.rule-updated': {
        sentence: msg`${actor} changed a firewall rule`,
        detail: p => pick(p, 'macro', 'destination_port', 'protocol'),
    },
    'server.firewall.policy-updated': {
        sentence: msg`${actor} changed a provider firewall policy`,
        detail: p => {
            const name = pick(p, 'policy')
            const on = p.is_enabled

            if (typeof on !== 'boolean') return name

            if (!name) return onOff(on)

            return on ? t`${name}: on` : t`${name}: off`
        },
    },
    'server.firewall.rule-deleted': {
        sentence: msg`${actor} deleted a firewall rule`,
        detail: () => null,
    },
    'server.port-forward.created': {
        sentence: msg`${actor} added a port forward`,
        detail: p => {
            const from = pick(p, 'public_port')
            const to = pick(p, 'private_port')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'server.port-forward.updated': {
        sentence: msg`${actor} changed a port forward`,
        detail: p => {
            const from = pick(p, 'public_port')
            const to = pick(p, 'private_port')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'server.port-forward.deleted': {
        sentence: msg`${actor} deleted a port forward`,
        detail: p => pick(p, 'public_port'),
    },
    'server.firewall.rule-moved': {
        sentence: msg`${actor} reordered a firewall rule`,
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'server.settings.auth-updated': {
        sentence: msg`${actor} changed the server credentials`,
        detail: p => valueLabel('credentials', p.type),
    },
    'server.settings.boot-order-updated': {
        sentence: msg`${actor} changed the boot order`,
        detail: p => names(p, 'order'),
    },
    'server.settings.network-updated': {
        sentence: msg`${actor} changed the network settings`,
        detail: p => names(p, 'nameservers'),
    },
    'server.media.mounted': { sentence: msg`${actor} mounted an ISO` },
    'server.media.unmounted': { sentence: msg`${actor} ejected an ISO` },
    'server.addresses.changed': {
        sentence: msg`The server’s addresses changed in a move`,
        detail: newAddresses,
    },

    // What happens to it without anybody asking
    'server.bandwidth.near-limit': {
        sentence: msg`The server used 80% of its bandwidth`,
        detail: usageOfLimit,
    },
    'server.bandwidth.limit-reached': {
        sentence: msg`The server used all of its bandwidth`,
        detail: usageOfLimit,
    },
    'server.restart.pending': {
        sentence: msg`The server needs a restart`,
        detail: p =>
            Array.isArray(p.changes) && p.changes.length > 0
                ? joinList(
                      p.changes.map(change =>
                          pendingChangeLabel(String(change))
                      )
                  )
                : null,
    },

    // Sharing
    'server.subuser.added': {
        sentence: msg`${actor} shared the server`,
        detail: p => pick(p, 'email'),
    },
    'server.subuser.updated': {
        sentence: msg`${actor} changed what someone can do`,
        detail: p => pick(p, 'email'),
    },
    'server.subuser.removed': {
        sentence: msg`${actor} removed access`,
        detail: p => pick(p, 'email'),
    },

    // Administrative actions on a server
    'admin.server.created': { sentence: msg`${actor} created the server` },
    'admin.server.updated': {
        sentence: msg`${actor} updated the server`,
        detail: changedFields,
    },
    'admin.server.owner-changed': {
        sentence: msg`${actor} changed the owner`,
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : to
        },
    },
    'admin.server.tags-updated': {
        sentence: msg`${actor} changed the tags`,
        detail: p => {
            const marked = (key: string, mark: string) =>
                Array.isArray(p[key]) ? p[key].map(tag => mark + tag) : []

            return (
                [...marked('added', '+'), ...marked('removed', '−')].join(
                    listSeparator()
                ) || null
            )
        },
    },
    'admin.server.deleted': { sentence: msg`${actor} deleted the server` },
    'admin.server.power-sent': {
        sentence: msg`${actor} sent a power command`,
        detail: powerDetail,
    },
    'admin.server.build-updated': {
        sentence: msg`${actor} changed the resource limits`,
        detail: changedFields,
    },
    'admin.server.suspended': {
        sentence: msg`${actor} suspended the server`,
        detail: p => pick(p, 'reason'),
    },
    'admin.server.unsuspended': {
        sentence: msg`${actor} unsuspended the server`,
        detail: () => null,
    },
    'admin.server.disk-created': {
        sentence: msg`${actor} added a disk`,
        detail: p => size(p, 'size'),
    },
    'admin.server.hardware-updated': {
        sentence: msg`${actor} changed the hardware settings`,
        detail: changedFields,
    },
    'admin.server.disk-moved': {
        sentence: msg`${actor} moved a disk`,
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? t`${from} to ${to}` : null
        },
    },
    'admin.server.disk-updated': {
        sentence: msg`${actor} resized a disk`,
        detail: p => {
            const from = size(p, 'from')
            const to = size(p, 'to')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'admin.server.disk-deleted': {
        sentence: msg`${actor} removed a disk`,
        detail: () => null,
    },
    'admin.server.restore-settings-applied': {
        sentence: msg`${actor} retried applying settings after a restore`,
        detail: () => null,
    },
    'admin.server.guest-confirmed': {
        sentence: msg`${actor} confirmed which VM is the server's`,
        detail: p => (p.vmid ? `VMID ${p.vmid}` : null),
    },
    'admin.server.addresses-added': {
        sentence: msg`${actor} added IP addresses`,
        detail: p => {
            const addresses = p.addresses

            return Array.isArray(addresses) ? addresses.join(', ') : null
        },
    },
    'admin.server.address-removed': {
        sentence: msg`${actor} removed an IP address`,
        detail: p => pick(p, 'address'),
    },
    'admin.server.primary-address-changed': {
        sentence: msg`${actor} changed the primary IP address`,
        detail: p => pick(p, 'address'),
    },
    'admin.server.rehomed': {
        sentence: msg`${actor} moved the server between nodes`,
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'admin.server.migration-canceled': {
        sentence: msg`${actor} canceled the server's migration`,
        detail: p => pick(p, 'node') ?? null,
    },
    'admin.server.migration-resumed': {
        sentence: msg`${actor} tried the server's migration again`,
        detail: p => pick(p, 'node') ?? null,
    },
    'admin.server.migration-queued': {
        sentence: msg`${actor} queued the server to migrate`,
        detail: p => pick(p, 'to') ?? null,
    },
    'admin.server.migrated': {
        sentence: msg`${actor} migrated the server`,
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'admin.server.imported': {
        sentence: msg`${actor} imported an existing VM`,
        detail: p => {
            const node = pick(p, 'node')
            const vmid = pick(p, 'vmid')

            return node && vmid ? `${node} · VMID ${vmid}` : null
        },
    },
    'admin.backup.deleted': { sentence: msg`${actor} deleted a backup` },

    // ISO library — panel-wide, so these name no node.
    'admin.iso.created': { sentence: msg`${actor} added an ISO` },
    'admin.iso.updated': {
        sentence: msg`${actor} updated an ISO`,
        detail: changedFields,
    },
    'admin.iso.deleted': { sentence: msg`${actor} deleted an ISO` },
    'admin.iso.uploaded': {
        sentence: msg`${actor} uploaded an ISO`,
        detail: p => (p.sha256 ? String(p.sha256).slice(0, 12) : null),
    },

    // Infrastructure
    'admin.node.created': { sentence: msg`${actor} created a node` },
    'admin.node.updated': {
        sentence: msg`${actor} updated a node`,
        detail: changedFields,
    },
    'admin.node.deleted': { sentence: msg`${actor} deleted a node` },
    'admin.node.unreachable': {
        sentence: msg`${actor} couldn't reach a node`,
    },
    'admin.node.recovered': { sentence: msg`${actor} reached a node again` },
    'admin.node.interface-created': {
        sentence: msg`${actor} added a network interface`,
    },
    'admin.node.interface-updated': {
        sentence: msg`${actor} updated a network interface`,
    },
    'admin.node.interface-deleted': {
        sentence: msg`${actor} deleted a network interface`,
    },
    'admin.node.access-blocked': {
        sentence: msg`${actor} blocked servers’ access to a node`,
    },
    'admin.node.access-allowed': {
        sentence: msg`${actor} allowed servers’ access to a node`,
    },
    'admin.node.vlan-created': {
        sentence: msg`${actor} declared a VLAN`,
        detail: p => pick(p, 'tag'),
    },
    'admin.node.vlan-updated': {
        sentence: msg`${actor} updated a VLAN`,
        detail: p => pick(p, 'tag'),
    },
    'admin.node.vlan-deleted': {
        sentence: msg`${actor} removed a VLAN`,
        detail: p => pick(p, 'tag'),
    },
    'admin.node.storage-created': { sentence: msg`${actor} added a storage` },
    'admin.node.storage-updated': { sentence: msg`${actor} updated a storage` },
    'admin.node.storage-deleted': {
        sentence: msg`${actor} removed a storage`,
        detail: p => {
            const backups = Number(p.backups)

            return (
                [
                    pick(p, 'name'),
                    backups > 0
                        ? plural(backups, {
                              one: 'with # backup',
                              other: 'with # backups',
                          })
                        : null,
                ]
                    .filter(Boolean)
                    .join(', ') || null
            )
        },
    },
    'admin.node-changes.resumed': {
        sentence: msg`${actor} let Convoy change nodes again after a restore`,
        detail: () => null,
    },
    'admin.cluster.unflagged': {
        sentence: msg`${actor} confirmed a cluster's members`,
        detail: defaultDetail,
    },
    'admin.cluster.firewall-approved': {
        sentence: msg`${actor} turned on the Proxmox firewall`,
        detail: defaultDetail,
    },
    'admin.node.storage-backup-order-updated': {
        sentence: msg`${actor} reordered backup storage`,
        detail: () => null,
    },
    'admin.node.cluster-ca-updated': {
        sentence: msg`${actor} updated a node's cluster CA`,
        detail: defaultDetail,
    },
    'admin.node.cluster-ca-held': {
        sentence: msg`${actor} held a node's new cluster CA for approval`,
        detail: defaultDetail,
    },
    'admin.node.cluster-ca-approved': {
        sentence: msg`${actor} approved a node's new cluster CA`,
        detail: defaultDetail,
    },
    'admin.location.created': { sentence: msg`${actor} created a location` },
    'admin.location.updated': {
        sentence: msg`${actor} updated a location`,
        detail: changedFields,
    },
    'admin.location.deleted': { sentence: msg`${actor} deleted a location` },
    'admin.relay.created': { sentence: msg`${actor} created a relay` },
    'admin.relay.updated': {
        sentence: msg`${actor} updated a relay`,
        detail: changedFields,
    },
    'admin.relay.deleted': { sentence: msg`${actor} deleted a relay` },
    'admin.anchor.enrollment-rotated': {
        sentence: msg`${actor} rotated an Anchor enrollment secret`,
    },
    'admin.anchor.enrollment-key-created': {
        sentence: msg`${actor} created an Anchor enrollment key`,
        // How many machines the key admits is the part worth reading at a
        // glance; an unlimited key is the one you want to notice in a feed.
        // The key's name is the entry's subject, so it is not repeated here.
        detail: p => {
            const maxUses = p.max_uses

            return typeof maxUses === 'number'
                ? plural(maxUses, { one: '# use', other: '# uses' })
                : t`unlimited uses`
        },
    },
    'admin.anchor.enrollment-key-revoked': {
        sentence: msg`${actor} revoked an Anchor enrollment key`,
    },
    'admin.anchor.enrollment-key-deleted': {
        sentence: msg`${actor} deleted an Anchor enrollment key`,
    },
    'admin.anchor.enrollment-key-updated': {
        sentence: msg`${actor} changed the tags on an Anchor enrollment key`,
        detail: p => (Array.isArray(p.tags) ? p.tags.join(', ') || null : null),
    },
    // No actor on these rows -- a machine presented a key and the panel acted.
    // The feed renders that as the panel itself, which is what happened.
    'admin.anchor.self-enrolled': {
        sentence: msg`${actor} enrolled a node with an Anchor key`,
        detail: p => pick(p, 'hostname', 'name'),
    },
    'admin.anchor.panel-key-rotated': {
        sentence: msg`${actor} started a panel key rotation`,
        detail: p => pick(p, 'fingerprint'),
    },
    'admin.anchor.panel-key-retired': {
        sentence: msg`${actor} retired the old panel key`,
        detail: p => pick(p, 'fingerprint'),
    },
    'admin.anchor.panel-key-replaced': {
        sentence: msg`${actor} replaced the panel key`,
        detail: p => pick(p, 'fingerprint'),
    },
    'admin.anchor.approved': {
        sentence: msg`${actor} approved an Anchor`,
        detail: p => pick(p, 'hostname', 'name'),
    },
    'admin.anchor.rejected': {
        sentence: msg`${actor} turned away an Anchor`,
        detail: p => pick(p, 'hostname', 'source_ip', 'name'),
    },

    // IP address management
    'admin.address-block-group.created': {
        sentence: msg`${actor} created a pool`,
    },
    'admin.address-block-group.updated': {
        sentence: msg`${actor} updated a pool`,
        detail: changedFields,
    },
    'admin.address-block-group.deleted': {
        sentence: msg`${actor} deleted a pool`,
    },
    'admin.address-block-group.node-attached': {
        sentence: msg`${actor} attached a node to a pool`,
        detail: () => null,
    },
    'admin.address-block-group.node-detached': {
        sentence: msg`${actor} detached a node from a pool`,
    },
    'admin.address-block.created': {
        sentence: msg`${actor} created an address block`,
    },
    'admin.address-block.updated': {
        sentence: msg`${actor} updated an address block`,
        detail: changedFields,
    },
    'admin.address-block.deleted': {
        sentence: msg`${actor} deleted an address block`,
    },
    'admin.address-block.moved': {
        sentence: msg`${actor} moved an address block`,
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? t`${from} to ${to}` : null
        },
    },
    'admin.address.generated': { sentence: msg`${actor} generated addresses` },
    'admin.address.updated': { sentence: msg`${actor} updated an address` },
    'admin.address.deleted': { sentence: msg`${actor} deleted an address` },
    'admin.address.reserved': { sentence: msg`${actor} reserved an address` },
    'admin.address.unreserved': {
        sentence: msg`${actor} released a reserved address`,
    },

    // Users, tokens and panel settings
    'admin.user.created': {
        sentence: msg`${actor} created a user`,
        detail: p => pick(p, 'email'),
    },
    'admin.user.updated': {
        sentence: msg`${actor} updated a user`,
        detail: changedFields,
    },
    'admin.user.deleted': { sentence: msg`${actor} deleted a user` },
    'admin.user.sso-token-generated': {
        sentence: msg`${actor} generated a sign-in link for a user`,
        detail: () => null,
    },
    'admin.user.invited': {
        sentence: msg`${actor} invited a user`,
        detail: () => null,
    },
    'admin.user.invite-revoked': {
        sentence: msg`${actor} revoked a user invitation`,
        detail: () => null,
    },
    'admin.user.role-changed': {
        sentence: msg`${actor} changed an admin role`,
        detail: p => pick(p, 'to') ?? t`no admin access`,
    },
    'admin.user.suspended': {
        sentence: msg`${actor} suspended a user`,
        detail: p => {
            const count = p.failed_servers
            const failed =
                typeof count === 'number' &&
                plural(count, {
                    one: '# server not suspended',
                    other: '# servers not suspended',
                })

            return (
                [pick(p, 'reason'), failed]
                    .filter(Boolean)
                    .join(listSeparator()) || null
            )
        },
    },
    'admin.user.unsuspended': {
        sentence: msg`${actor} unsuspended a user`,
        detail: ({ failed_servers: count }) =>
            typeof count === 'number'
                ? plural(count, {
                      one: '# server still suspended',
                      other: '# servers still suspended',
                  })
                : null,
    },
    'admin.user.type-changed': {
        sentence: msg`${actor} changed an account type`,
        detail: p => valueLabel('accountType', p.to),
    },
    'admin.role.created': { sentence: msg`${actor} created an admin role` },
    'admin.role.updated': { sentence: msg`${actor} updated an admin role` },
    'admin.role.deleted': { sentence: msg`${actor} deleted an admin role` },
    'admin.token.created': {
        sentence: msg`${actor} created an application token`,
    },
    'admin.token.updated': {
        sentence: msg`${actor} updated an application token`,
    },
    'admin.token.deleted': {
        sentence: msg`${actor} revoked an application token`,
    },
    'admin.backup-policy.created': {
        sentence: msg`${actor} created a backup policy`,
    },
    'admin.backup-policy.updated': {
        sentence: msg`${actor} updated a backup policy`,
    },
    'admin.backup-policy.deleted': {
        sentence: msg`${actor} deleted a backup policy`,
    },
    'admin.firewall-policy.created': {
        sentence: msg`${actor} created a firewall policy`,
    },
    'admin.firewall-policy.updated': {
        sentence: msg`${actor} updated a firewall policy`,
    },
    'admin.firewall-policy.deleted': {
        sentence: msg`${actor} deleted a firewall policy`,
    },
    'admin.webhook.created': { sentence: msg`${actor} created a webhook` },
    'admin.webhook.updated': { sentence: msg`${actor} updated a webhook` },
    'admin.webhook.deleted': { sentence: msg`${actor} deleted a webhook` },
    'admin.webhook.tested': {
        sentence: msg`${actor} sent a test event to a webhook`,
    },
    'admin.settings.account-updated': {
        sentence: msg`${actor} changed the account settings`,
        detail: () => null,
    },
    'admin.settings.anchor-updated': {
        sentence: msg`${actor} changed the Anchor settings`,
        detail: () => null,
    },
    'admin.settings.bandwidth-updated': {
        sentence: msg`${actor} changed the bandwidth settings`,
        detail: p => valueLabel('overageAction', p.overage_action),
    },
    'admin.settings.mail-updated': {
        sentence: msg`${actor} changed the mail settings`,
        detail: p => pick(p, 'host'),
    },
    'admin.settings.mail-tested': {
        sentence: msg`${actor} sent a test email`,
        detail: p => pick(p, 'host'),
    },
    'admin.settings.nameservers-updated': {
        sentence: msg`${actor} changed the default nameservers`,
        detail: p => names(p, 'nameservers'),
    },
    'admin.settings.oauth-updated': {
        sentence: msg`${actor} changed the single sign-on settings`,
        detail: p => changedFields(p),
    },
    'admin.settings.permissions-updated': {
        sentence: msg`${actor} updated the sharing settings`,
        detail: () => null,
    },
    'admin.settings.telemetry-updated': {
        sentence: msg`${actor} changed the telemetry setting`,
        detail: p => onOff(p.enabled === true),
    },

    // Presets and images
    'admin.server-preset.created': {
        sentence: msg`${actor} created a server preset`,
    },
    'admin.server-preset.updated': {
        sentence: msg`${actor} updated a server preset`,
        detail: changedFields,
    },
    'admin.server-preset.deleted': {
        sentence: msg`${actor} deleted a server preset`,
    },
    'admin.image-group.created': {
        sentence: msg`${actor} created an image group`,
    },
    'admin.image-group.updated': {
        sentence: msg`${actor} updated an image group`,
        detail: changedFields,
    },
    'admin.image-group.deleted': {
        sentence: msg`${actor} deleted an image group`,
    },
    'admin.image.created': { sentence: msg`${actor} created an image` },
    'admin.image.updated': {
        sentence: msg`${actor} updated an image`,
        detail: changedFields,
    },
    'admin.image.deleted': { sentence: msg`${actor} deleted an image` },
    'admin.image-version.created': {
        sentence: msg`${actor} published an image version`,
        detail: p => (p.version ? String(p.version) : null),
    },
    'admin.image-version.updated': {
        sentence: msg`${actor} changed an image version`,
        detail: p => (p.version ? String(p.version) : null),
    },
    'admin.image-version.deleted': {
        sentence: msg`${actor} deleted an image version`,
        detail: p => (p.version ? String(p.version) : null),
    },
    'admin.image.uploaded': {
        sentence: msg`${actor} uploaded a disk image`,
        detail: p => (p.sha256 ? String(p.sha256).slice(0, 12) : null),
    },
    'admin.image.imported': {
        sentence: msg`${actor} imported an image from the catalog`,
        detail: p => pick(p, 'slug'),
    },
    'admin.provisioner.created': {
        sentence: msg`${actor} created a provisioner`,
    },
    'admin.provisioner.updated': {
        sentence: msg`${actor} updated a provisioner`,
        detail: changedFields,
    },
    'admin.provisioner.deleted': {
        sentence: msg`${actor} deleted a provisioner`,
    },
}

/**
 * Names no longer written, kept so old rows still read as sentences.
 *
 * Never delete an entry here: the row it explains cannot be migrated, because
 * the string is the only record of what the event meant at the time.
 */
const RETIRED_EVENT_COPY: Record<string, AuditEventCopy | undefined> = {
    // ISOs stopped belonging to a node when the library moved into the panel.
    'admin.node.iso-created': { sentence: msg`${actor} added an ISO` },
    'admin.node.iso-updated': { sentence: msg`${actor} updated an ISO` },
    'admin.node.iso-deleted': { sentence: msg`${actor} deleted an ISO` },
    // Templates became images.
    'admin.template-group.created': {
        sentence: msg`${actor} created a template group`,
    },
    'admin.template-group.updated': {
        sentence: msg`${actor} updated a template group`,
    },
    'admin.template-group.deleted': {
        sentence: msg`${actor} deleted a template group`,
    },
    'admin.template.created': { sentence: msg`${actor} created a template` },
    'admin.template.updated': { sentence: msg`${actor} updated a template` },
    'admin.template.deleted': { sentence: msg`${actor} deleted a template` },
}

/** The sentence for one entry, and to what where that adds something. */
export const describeAuditEvent = (
    event: AuditEvent,
    properties: AuditProperties
): { sentence: MessageDescriptor | null; detail: string | null } => {
    // Audit rows keep the event string they were written with, forever, so a
    // name retired in a later release is still in the table and still has to
    // render. The row falls back on the raw string, which beats throwing on a
    // row nobody can edit -- and it is why these names are append-only: rename
    // one and every historical row loses its sentence.
    const copy = AUDIT_EVENT_COPY[event] ?? RETIRED_EVENT_COPY[event]

    if (!copy) {
        return { sentence: null, detail: defaultDetail(properties) }
    }

    return {
        sentence: copy.sentence,
        detail: (copy.detail ?? defaultDetail)(properties),
    }
}

/** An event's sentence as text, for a list of events rather than of entries. */
export const auditEventSentence = (
    event: string,
    actor: string
): string | null => {
    const copy = AUDIT_EVENT_COPY[event as AuditEvent] as
        | AuditEventCopy
        | undefined

    return copy ? i18n._({ ...copy.sentence, values: { actor } }) : null
}
