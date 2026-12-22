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
import { isolate } from '@/utils/bidi.ts'

type AuditEvent = App.Enums.Audit.AuditEvent

export type AuditProperties = Record<string, unknown>

export interface AuditEventCopy {
    /** Reads directly after the actor's name: "Eric started the server". */
    verb: string
    /**
     * A short qualifier shown beside the sentence, or null when this entry has
     * nothing worth adding. Falls back to {@link defaultDetail}.
     */
    detail?: (properties: AuditProperties) => string | null
}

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

    const fields = changed.map(field => String(field).replace(/_/g, ' '))

    if (fields.length === 1) return fields[0]

    return `${fields.slice(0, -1).join(', ')} and ${fields[fields.length - 1]}`
}

const powerDetail = (properties: AuditProperties): string | null =>
    pick(properties, 'command')

export const AUDIT_EVENT_COPY: Record<AuditEvent, AuditEventCopy> = {
    // Authentication
    'auth.login.succeeded': { verb: 'signed in', detail: () => null },
    'auth.login.failed': {
        verb: 'failed to sign in',
        detail: p => pick(p, 'email'),
    },
    'auth.logout': { verb: 'signed out', detail: () => null },
    'auth.invite.accepted': { verb: 'accepted their invitation' },
    'auth.password-reset.requested': {
        verb: 'asked for a password reset link',
        detail: p => pick(p, 'ip'),
    },
    'auth.password-reset.completed': {
        verb: 'reset their password',
        detail: p => pick(p, 'ip'),
    },

    // Account and credentials
    'account.profile.updated': {
        verb: 'updated their profile',
        detail: changedFields,
    },
    'account.avatar.updated': {
        verb: 'changed their profile picture',
        detail: () => null,
    },
    'account.password.updated': {
        verb: 'changed their password',
        detail: () => null,
    },
    'account.two-factor.enabled': {
        verb: 'started setting up two-factor authentication',
        detail: () => null,
    },
    'account.two-factor.confirmed': {
        verb: 'enabled two-factor authentication',
        detail: () => null,
    },
    'account.two-factor.disabled': {
        verb: 'disabled two-factor authentication',
        detail: () => null,
    },
    'account.recovery-codes.regenerated': {
        verb: 'regenerated their recovery codes',
        detail: () => null,
    },
    'account.passkey.created': { verb: 'added a passkey' },
    'account.passkey.renamed': {
        verb: 'renamed a passkey',
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : to
        },
    },
    'account.passkey.deleted': { verb: 'removed a passkey' },
    'account.ssh-key.created': { verb: 'added an SSH key' },
    'account.ssh-key.deleted': { verb: 'removed an SSH key' },
    'account.api-key.created': { verb: 'created an API key' },
    'account.api-key.deleted': { verb: 'revoked an API key' },
    'account.session.revoked': {
        verb: 'signed out another session',
        detail: p => pick(p, 'ip'),
    },
    'account.sessions.revoked': {
        verb: 'signed out every session',
        detail: p =>
            typeof p.count === 'number'
                ? `${p.count} ${p.count === 1 ? 'session' : 'sessions'}`
                : null,
    },
    'account.other-sessions.revoked': {
        verb: 'signed out all other sessions',
        detail: p =>
            typeof p.count === 'number'
                ? `${p.count} ${p.count === 1 ? 'session' : 'sessions'}`
                : null,
    },
    'account.oauth-connection.created': {
        verb: 'connected a linked account',
    },
    'account.oauth-connection.deleted': {
        verb: 'disconnected a linked account',
    },

    // Server actions
    'server.power.sent': { verb: 'sent a power command', detail: powerDetail },
    'server.reinstalled': { verb: 'reinstalled the server' },
    'server.installation.retried': {
        verb: 'retried the installation',
        detail: () => null,
    },
    'server.renamed': { verb: 'renamed the server' },
    'server.console.session-created': {
        verb: 'opened a console session',
        detail: p => pick(p, 'type'),
    },
    'server.console.display-enabled': {
        verb: 'enabled the display console',
        detail: () => null,
    },
    'server.console.serial-enabled': {
        verb: 'enabled the serial console',
        detail: () => null,
    },
    'server.backup.created': { verb: 'created a backup' },
    'server.backup.deleted': { verb: 'deleted a backup' },
    'server.backup.locked': { verb: 'locked a backup' },
    'server.backup.unlocked': { verb: 'unlocked a backup' },
    // Recorded when the restore is asked for, and the restore can still fail.
    'server.backup.restored': { verb: 'started restoring a backup' },
    'server.backup.restore-failed': { verb: "couldn't restore a backup" },
    'server.backup-schedule.created': {
        verb: 'added a backup schedule',
        detail: p => pick(p, 'schedule'),
    },
    'server.backup-schedule.updated': {
        verb: 'changed a backup schedule',
        detail: p => pick(p, 'schedule'),
    },
    'server.backup-schedule.deleted': {
        verb: 'deleted a backup schedule',
        detail: p => pick(p, 'schedule'),
    },
    'server.backup-policy.updated': {
        verb: 'changed a backup policy',
        detail: p => pick(p, 'policy'),
    },
    'server.backup-policy.reset': {
        verb: 'reset a backup policy',
        detail: p => pick(p, 'policy'),
    },
    'server.firewall.options-updated': {
        verb: 'changed the firewall policy',
        detail: p => {
            const inbound = pick(p, 'inbound_policy')
            const outbound = pick(p, 'outbound_policy')

            return inbound && outbound ? `in ${inbound}, out ${outbound}` : null
        },
    },
    'server.firewall.rule-created': {
        verb: 'added a firewall rule',
        detail: p => pick(p, 'macro', 'destination_port', 'protocol'),
    },
    'server.firewall.rule-updated': {
        verb: 'changed a firewall rule',
        detail: p => pick(p, 'macro', 'destination_port', 'protocol'),
    },
    'server.firewall.policy-updated': {
        verb: 'changed a provider firewall policy',
        detail: p => {
            const name = pick(p, 'policy')
            const on = p.is_enabled

            if (typeof on !== 'boolean') return name

            return name ? `${name}: ${on ? 'on' : 'off'}` : on ? 'on' : 'off'
        },
    },
    'server.firewall.rule-deleted': {
        verb: 'deleted a firewall rule',
        detail: () => null,
    },
    'server.port-forward.created': {
        verb: 'added a port forward',
        detail: p => {
            const from = pick(p, 'public_port')
            const to = pick(p, 'private_port')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'server.port-forward.updated': {
        verb: 'changed a port forward',
        detail: p => {
            const from = pick(p, 'public_port')
            const to = pick(p, 'private_port')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'server.port-forward.deleted': {
        verb: 'deleted a port forward',
        detail: p => pick(p, 'public_port'),
    },
    'server.firewall.rule-moved': {
        verb: 'reordered a firewall rule',
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'server.settings.auth-updated': {
        verb: 'changed the server credentials',
        detail: p => pick(p, 'type'),
    },
    'server.settings.boot-order-updated': {
        verb: 'changed the boot order',
        detail: () => null,
    },
    'server.settings.network-updated': {
        verb: 'changed the network settings',
        detail: () => null,
    },
    'server.media.mounted': { verb: 'mounted an ISO' },
    'server.media.unmounted': { verb: 'unmounted an ISO' },

    // Sharing
    'server.subuser.added': {
        verb: 'shared the server',
        detail: p => pick(p, 'email'),
    },
    'server.subuser.updated': {
        verb: 'changed what someone can do',
        detail: p => pick(p, 'email'),
    },
    'server.subuser.removed': {
        verb: 'removed access',
        detail: p => pick(p, 'email'),
    },

    // Administrative actions on a server
    'admin.server.created': { verb: 'created the server' },
    'admin.server.updated': {
        verb: 'updated the server',
        detail: changedFields,
    },
    'admin.server.owner-changed': {
        verb: 'changed the owner',
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : to
        },
    },
    'admin.server.deleted': { verb: 'deleted the server' },
    'admin.server.power-sent': {
        verb: 'sent a power command',
        detail: powerDetail,
    },
    'admin.server.build-updated': {
        verb: 'changed the resource limits',
        detail: changedFields,
    },
    'admin.server.suspended': {
        verb: 'suspended the server',
        detail: () => null,
    },
    'admin.server.unsuspended': {
        verb: 'unsuspended the server',
        detail: () => null,
    },
    'admin.server.disk-created': {
        verb: 'added a disk',
        detail: p => pick(p, 'size'),
    },
    'admin.server.hardware-updated': {
        verb: 'changed the hardware settings',
        detail: changedFields,
    },
    'admin.server.disk-moved': {
        verb: 'moved a disk',
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} to ${to}` : null
        },
    },
    'admin.server.disk-updated': {
        verb: 'resized a disk',
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'admin.server.disk-deleted': { verb: 'removed a disk', detail: () => null },
    'admin.server.restore-settings-applied': {
        verb: 'retried applying settings after a restore',
        detail: () => null,
    },
    'admin.server.addresses-added': {
        verb: 'added IP addresses',
        detail: p => {
            const addresses = p.addresses

            return Array.isArray(addresses) ? addresses.join(', ') : null
        },
    },
    'admin.server.address-removed': {
        verb: 'removed an IP address',
        detail: p => pick(p, 'address'),
    },
    'admin.server.primary-address-changed': {
        verb: 'changed the primary IP address',
        detail: p => pick(p, 'address'),
    },
    'admin.server.rehomed': {
        verb: 'moved the server between nodes',
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'admin.server.migrated': {
        verb: 'migrated the server',
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} → ${to}` : null
        },
    },
    'admin.server.imported': {
        verb: 'imported an existing VM',
        detail: p => {
            const node = pick(p, 'node')
            const vmid = pick(p, 'vmid')

            return node && vmid ? `${node} · VMID ${vmid}` : null
        },
    },
    'admin.backup.deleted': { verb: 'deleted a backup' },

    // ISO library — panel-wide, so these name no node.
    'admin.iso.created': { verb: 'added an ISO' },
    'admin.iso.updated': { verb: 'updated an ISO', detail: changedFields },
    'admin.iso.deleted': { verb: 'deleted an ISO' },
    'admin.iso.uploaded': {
        verb: 'uploaded an ISO',
        detail: p => (p.sha256 ? String(p.sha256).slice(0, 12) : null),
    },

    // Infrastructure
    'admin.node.created': { verb: 'created a node' },
    'admin.node.updated': { verb: 'updated a node', detail: changedFields },
    'admin.node.deleted': { verb: 'deleted a node' },
    'admin.node.interface-created': { verb: 'added a network interface' },
    'admin.node.interface-updated': { verb: 'updated a network interface' },
    'admin.node.interface-deleted': { verb: 'deleted a network interface' },
    'admin.node.vlan-created': {
        verb: 'declared a VLAN',
        detail: p => pick(p, 'tag'),
    },
    'admin.node.vlan-updated': {
        verb: 'updated a VLAN',
        detail: p => pick(p, 'tag'),
    },
    'admin.node.vlan-deleted': {
        verb: 'removed a VLAN',
        detail: p => pick(p, 'tag'),
    },
    'admin.node.storage-created': { verb: 'added a storage' },
    'admin.node.storage-updated': { verb: 'updated a storage' },
    'admin.node.storage-deleted': { verb: 'removed a storage' },
    'admin.cluster.unflagged': {
        verb: "confirmed a cluster's members",
        detail: defaultDetail,
    },
    'admin.cluster.firewall-approved': {
        verb: 'turned on the Proxmox firewall',
        detail: defaultDetail,
    },
    'admin.node.storage-backup-order-updated': {
        verb: 'reordered backup storage',
        detail: () => null,
    },
    'admin.node.cluster-ca-updated': {
        verb: "updated a node's cluster CA",
        detail: defaultDetail,
    },
    'admin.node.cluster-ca-held': {
        verb: "held a node's new cluster CA for approval",
        detail: defaultDetail,
    },
    'admin.node.cluster-ca-approved': {
        verb: "approved a node's new cluster CA",
        detail: defaultDetail,
    },
    'admin.location.created': { verb: 'created a location' },
    'admin.location.updated': {
        verb: 'updated a location',
        detail: changedFields,
    },
    'admin.location.deleted': { verb: 'deleted a location' },
    'admin.relay.created': { verb: 'created a relay' },
    'admin.relay.updated': { verb: 'updated a relay', detail: changedFields },
    'admin.relay.deleted': { verb: 'deleted a relay' },
    'admin.anchor.enrollment-rotated': {
        verb: 'rotated an Anchor enrollment secret',
    },
    'admin.anchor.enrollment-key-created': {
        verb: 'created an Anchor enrollment key',
        // How many machines the key admits is the part worth reading at a
        // glance; an unlimited key is the one you want to notice in a feed.
        // The key's name is the entry's subject, so it is not repeated here.
        detail: p => {
            const maxUses = p.max_uses

            return typeof maxUses === 'number'
                ? `${maxUses} use${maxUses === 1 ? '' : 's'}`
                : 'unlimited uses'
        },
    },
    'admin.anchor.enrollment-key-revoked': {
        verb: 'revoked an Anchor enrollment key',
    },
    'admin.anchor.enrollment-key-deleted': {
        verb: 'deleted an Anchor enrollment key',
    },
    'admin.anchor.enrollment-key-updated': {
        verb: 'changed the tags on an Anchor enrollment key',
        detail: p => (Array.isArray(p.tags) ? p.tags.join(', ') || null : null),
    },
    // No actor on these rows -- a machine presented a key and the panel acted.
    // The feed renders that as the panel itself, which is what happened.
    'admin.anchor.self-enrolled': {
        verb: 'enrolled a node with an Anchor key',
        detail: p => pick(p, 'hostname', 'name'),
    },
    'admin.anchor.panel-key-rotated': {
        verb: 'started a panel key rotation',
        detail: p => pick(p, 'fingerprint'),
    },
    'admin.anchor.panel-key-retired': {
        verb: 'retired the old panel key',
        detail: p => pick(p, 'fingerprint'),
    },
    'admin.anchor.panel-key-replaced': {
        verb: 'replaced the panel key',
        detail: p => pick(p, 'fingerprint'),
    },
    'admin.anchor.approved': {
        verb: 'approved an Anchor',
        detail: p => pick(p, 'hostname', 'name'),
    },
    'admin.anchor.rejected': {
        verb: 'turned away an Anchor',
        detail: p => pick(p, 'hostname', 'source_ip', 'name'),
    },

    // IP address management
    'admin.address-block-group.created': { verb: 'created an address pool' },
    'admin.address-block-group.updated': {
        verb: 'updated an address pool',
        detail: changedFields,
    },
    'admin.address-block-group.deleted': { verb: 'deleted an address pool' },
    'admin.address-block-group.node-attached': {
        verb: 'attached a node to an address pool',
        detail: () => null,
    },
    'admin.address-block-group.node-detached': {
        verb: 'detached a node from an address pool',
    },
    'admin.address-block.created': { verb: 'created an address block' },
    'admin.address-block.updated': {
        verb: 'updated an address block',
        detail: changedFields,
    },
    'admin.address-block.deleted': { verb: 'deleted an address block' },
    'admin.address-block.moved': {
        verb: 'moved an address block',
        detail: p => {
            const from = pick(p, 'from')
            const to = pick(p, 'to')

            return from && to ? `${from} to ${to}` : null
        },
    },
    'admin.address.generated': { verb: 'generated addresses' },
    'admin.address.updated': { verb: 'updated an address' },
    'admin.address.deleted': { verb: 'deleted an address' },
    'admin.address.reserved': { verb: 'reserved an address' },
    'admin.address.unreserved': { verb: 'released a reserved address' },

    // Users, tokens and panel settings
    'admin.user.created': {
        verb: 'created a user',
        detail: p => pick(p, 'email'),
    },
    'admin.user.updated': { verb: 'updated a user', detail: changedFields },
    'admin.user.deleted': { verb: 'deleted a user' },
    'admin.user.sso-token-generated': {
        verb: 'generated a sign-in link for a user',
        detail: () => null,
    },
    'admin.user.invited': { verb: 'invited a user', detail: () => null },
    'admin.user.invite-revoked': {
        verb: 'revoked a user invitation',
        detail: () => null,
    },
    'admin.user.role-changed': {
        verb: 'changed an admin role',
        detail: p => pick(p, 'to') ?? 'no admin access',
    },
    'admin.user.suspended': {
        verb: 'suspended a user',
        detail: p =>
            typeof p.failed_servers === 'number'
                ? `${p.failed_servers} ${p.failed_servers === 1 ? 'server' : 'servers'} not suspended`
                : null,
    },
    'admin.user.unsuspended': {
        verb: 'unsuspended a user',
        detail: p =>
            typeof p.failed_servers === 'number'
                ? `${p.failed_servers} ${p.failed_servers === 1 ? 'server' : 'servers'} still suspended`
                : null,
    },
    'admin.user.type-changed': {
        verb: 'changed an account type',
        detail: p => pick(p, 'to'),
    },
    'admin.role.created': { verb: 'created an admin role' },
    'admin.role.updated': { verb: 'updated an admin role' },
    'admin.role.deleted': { verb: 'deleted an admin role' },
    'admin.token.created': { verb: 'created an application token' },
    'admin.token.updated': { verb: 'updated an application token' },
    'admin.token.deleted': { verb: 'revoked an application token' },
    'admin.backup-policy.created': { verb: 'created a backup policy' },
    'admin.backup-policy.updated': { verb: 'updated a backup policy' },
    'admin.backup-policy.deleted': { verb: 'deleted a backup policy' },
    'admin.firewall-policy.created': { verb: 'created a firewall policy' },
    'admin.firewall-policy.updated': { verb: 'updated a firewall policy' },
    'admin.firewall-policy.deleted': { verb: 'deleted a firewall policy' },
    'admin.webhook.created': { verb: 'created a webhook' },
    'admin.webhook.updated': { verb: 'updated a webhook' },
    'admin.webhook.deleted': { verb: 'deleted a webhook' },
    'admin.webhook.tested': { verb: 'sent a test event to a webhook' },
    'admin.settings.account-updated': {
        verb: 'changed the account settings',
        detail: () => null,
    },
    'admin.settings.anchor-updated': {
        verb: 'changed the Anchor settings',
        detail: () => null,
    },
    'admin.settings.bandwidth-updated': {
        verb: 'changed the bandwidth settings',
        detail: p => pick(p, 'overage_action'),
    },
    'admin.settings.mail-updated': {
        verb: 'changed the mail settings',
        detail: p => pick(p, 'host'),
    },
    'admin.settings.mail-tested': {
        verb: 'sent a test email',
        detail: p => pick(p, 'host'),
    },
    'admin.settings.oauth-updated': {
        verb: 'changed the single sign-on settings',
        detail: p => changedFields(p),
    },
    'admin.settings.permissions-updated': {
        verb: 'updated the sharing settings',
        detail: () => null,
    },
    'admin.settings.telemetry-updated': {
        verb: 'changed the telemetry setting',
        detail: p => (p.enabled === true ? 'on' : 'off'),
    },

    // Presets and images
    'admin.server-preset.created': { verb: 'created a server preset' },
    'admin.server-preset.updated': {
        verb: 'updated a server preset',
        detail: changedFields,
    },
    'admin.server-preset.deleted': { verb: 'deleted a server preset' },
    'admin.image-group.created': { verb: 'created an image group' },
    'admin.image-group.updated': {
        verb: 'updated an image group',
        detail: changedFields,
    },
    'admin.image-group.deleted': { verb: 'deleted an image group' },
    'admin.image.created': { verb: 'created an image' },
    'admin.image.updated': {
        verb: 'updated an image',
        detail: changedFields,
    },
    'admin.image.deleted': { verb: 'deleted an image' },
    'admin.image-version.created': {
        verb: 'published an image version',
        detail: p => (p.version ? String(p.version) : null),
    },
    'admin.image-version.updated': {
        verb: 'changed an image version',
        detail: p => (p.version ? String(p.version) : null),
    },
    'admin.image-version.deleted': {
        verb: 'deleted an image version',
        detail: p => (p.version ? String(p.version) : null),
    },
    'admin.image.uploaded': {
        verb: 'uploaded a disk image',
        detail: p => (p.sha256 ? String(p.sha256).slice(0, 12) : null),
    },
    'admin.image.imported': {
        verb: 'imported an image from the catalogue',
        detail: p => pick(p, 'slug'),
    },
    'admin.provisioner.created': { verb: 'created a provisioner' },
    'admin.provisioner.updated': {
        verb: 'updated a provisioner',
        detail: changedFields,
    },
    'admin.provisioner.deleted': { verb: 'deleted a provisioner' },
}

/**
 * Names no longer written, kept so old rows still read as sentences.
 *
 * Never delete an entry here: the row it explains cannot be migrated, because
 * the string is the only record of what the event meant at the time.
 */
const RETIRED_EVENT_COPY: Record<string, AuditEventCopy | undefined> = {
    // ISOs stopped belonging to a node when the library moved into the panel.
    'admin.node.iso-created': { verb: 'added an ISO' },
    'admin.node.iso-updated': { verb: 'updated an ISO' },
    'admin.node.iso-deleted': { verb: 'deleted an ISO' },
    // Templates became images.
    'admin.template-group.created': { verb: 'created a template group' },
    'admin.template-group.updated': { verb: 'updated a template group' },
    'admin.template-group.deleted': { verb: 'deleted a template group' },
    'admin.template.created': { verb: 'created a template' },
    'admin.template.updated': { verb: 'updated a template' },
    'admin.template.deleted': { verb: 'deleted a template' },
}

/** The sentence for one entry: what was done, and to what where that adds something. */
export const describeAuditEvent = (
    event: AuditEvent,
    properties: AuditProperties
): { verb: string; detail: string | null } => {
    // Audit rows keep the event string they were written with, forever, so a
    // name retired in a later release is still in the table and still has to
    // render. Falling back on the raw string beats throwing on a row nobody can
    // edit -- and it is why these names are append-only: rename one and every
    // historical row loses its sentence.
    const copy = AUDIT_EVENT_COPY[event] ?? RETIRED_EVENT_COPY[event]

    if (!copy) {
        return { verb: event, detail: defaultDetail(properties) }
    }

    return {
        verb: copy.verb,
        detail: (copy.detail ?? defaultDetail)(properties),
    }
}
