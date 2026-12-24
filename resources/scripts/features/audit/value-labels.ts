import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'

/*
 * Wording for the raw values an audit row records: column names, enum cases and
 * model names. Rows outlive the code that wrote them, so a value with no entry
 * here still shows as it was stored.
 */

const fieldLabels: Record<string, MessageDescriptor | undefined> = {
    // Accounts
    name: msg`name`,
    email: msg`email`,
    password: msg`password`,
    locale: msg`language`,
    type: msg`type`,
    admin_role_id: msg`admin role`,
    external_id: msg`external ID`,

    // Servers
    hostname: msg`hostname`,
    cpu: msg`CPU`,
    memory: msg`memory`,
    disk: msg`disk`,
    vlan_tag: msg`VLAN tag`,
    network_interface_id: msg`network interface`,
    backup_count_limit: msg`backup count limit`,
    backup_size_limit: msg`backup size limit`,
    bandwidth_limit: msg`bandwidth limit`,
    bandwidth_reset_day: msg`bandwidth reset day`,
    bandwidth_usage: msg`bandwidth usage`,
    speed_limit: msg`speed limit`,
    overage_penalty: msg`overage penalty`,
    cpu_type: msg`CPU type`,
    qemu_agent: msg`QEMU guest agent`,
    start_on_boot: msg`start on boot`,

    // Nodes and relays
    display_name: msg`display name`,
    fqdn: msg`address`,
    should_verify_tls: msg`TLS verification`,
    tls_ca: msg`TLS CA`,
    socket_count: msg`socket count`,
    core_count: msg`core count`,
    cpu_count: msg`CPU count`,
    memory_overallocate: msg`memory overallocation`,
    cpu_overallocate: msg`CPU overallocation`,
    is_accepting_servers: msg`accepting servers`,
    nameservers: msg`nameservers`,
    tags: msg`tags`,
    relay_id: msg`relay`,
    agent_public_url: msg`Anchor URL`,
    agent_panel_url_override: msg`panel URL`,
    public_url: msg`public URL`,
    panel_url_override: msg`panel URL`,

    // Pools and blocks
    description: msg`description`,
    base_ip: msg`base IP`,
    gateway: msg`gateway`,
    mac_address: msg`MAC address`,
    prefix_length_from: msg`source prefix length`,
    prefix_length_to: msg`output prefix length`,

    // Images, ISOs, presets and provisioners
    icon: msg`icon`,
    sort_order: msg`sort order`,
    is_admin_only: msg`admin only`,
    hardware: msg`hardware`,
    provisioners: msg`provisioners`,
    file_name: msg`file name`,
    url: msg`URL`,
    settings: msg`settings`,
    script: msg`script`,
    fields: msg`fields`,

    // Single sign-on
    registration: msg`registration`,
    oidc_label: msg`OpenID Connect label`,
    oidc_base_url: msg`OpenID Connect base URL`,
    oidc_scopes: msg`OpenID Connect scopes`,
    oidc_auth_url: msg`OpenID Connect authorization URL`,
    oidc_token_url: msg`OpenID Connect token URL`,
    oidc_userinfo_url: msg`OpenID Connect user info URL`,
}

const providerNames: Record<string, string | undefined> = {
    google: 'Google',
    github: 'GitHub',
    gitlab: 'GitLab',
    oidc: 'OpenID Connect',
}

/** `google_client_id` and the like: the same four settings for every provider. */
const providerField = (field: string): string | null => {
    const [, key, setting] =
        /^([a-z]+)_(enabled|client_id|client_secret|trust_email)$/.exec(
            field
        ) ?? []
    const provider = key === undefined ? undefined : providerNames[key]

    if (provider === undefined) return null

    switch (setting) {
        case 'enabled':
            return t`${provider} sign-in`
        case 'client_id':
            return t`${provider} client ID`
        case 'client_secret':
            return t`${provider} client secret`
        default:
            return t`${provider} email trust`
    }
}

/** The name of a changed column, worded to sit in a list. */
export const fieldLabel = (field: string): string => {
    const label = fieldLabels[field]

    return label
        ? i18n._(label)
        : (providerField(field) ?? field.replace(/_/g, ' '))
}

/** What waits for a restart, by the values of `PendingChange`. */
const pendingChangeLabels = {
    password: msg`password`,
    ssh_keys: msg`SSH keys`,
    hostname: msg`hostname`,
    nameservers: msg`nameservers`,
    addresses: msg`IP addresses`,
    memory: msg`memory`,
    cpu: msg`vCPUs`,
    boot_order: msg`boot order`,
    hardware: msg`hardware settings`,
} satisfies Record<App.Enums.Server.PendingChange, MessageDescriptor>

export const pendingChangeLabel = (change: string): string => {
    const label = (
        pendingChangeLabels as Record<string, MessageDescriptor | undefined>
    )[change]

    return label ? i18n._(label) : change.replace(/_/g, ' ')
}

/** Values of the enums a row can record, by the property they are stored under. */
const valueLabels = {
    command: {
        start: msg`Start`,
        restart: msg`Restart`,
        reset: msg`Force restart`,
        resume: msg({ message: 'Resume', context: 'power action' }),
        shutdown: msg`Shut down`,
        kill: msg`Force off`,
        suspend: msg({ message: 'Suspend', context: 'power action' }),
    } satisfies Record<App.Enums.Server.PowerCommand, MessageDescriptor>,
    credentials: {
        ssh_keys: msg`SSH keys`,
        password: msg`Password`,
    } satisfies Record<App.Enums.Server.AuthenticationType, MessageDescriptor>,
    console: {
        novnc: msg`display`,
        xtermjs: msg`serial terminal`,
    } satisfies Record<App.Enums.Server.ConsoleType, MessageDescriptor>,
    /** What happens to traffic no rule matches. */
    firewall: {
        ACCEPT: msg`allowed`,
        DROP: msg`dropped`,
        REJECT: msg`rejected`,
    } satisfies Record<
        App.Enums.Server.Firewall.FirewallPolicy,
        MessageDescriptor
    >,
    accountType: {
        standard: msg`Customer`,
        guest: msg`Guest`,
    } satisfies Record<App.Enums.User.UserType, MessageDescriptor>,
    overageAction: {
        throttle: msg`Throttle`,
        disconnect: msg`Disconnect`,
    } satisfies Record<
        App.Enums.Server.OveragePenaltyAction,
        MessageDescriptor
    >,
}

export const valueLabel = (
    kind: keyof typeof valueLabels,
    value: unknown
): string | null => {
    if (typeof value !== 'string' || value === '') return null

    const labels: Record<string, MessageDescriptor | undefined> =
        valueLabels[kind]
    const label = labels[value]

    return label ? i18n._(label) : value
}

const subjectTypeLabels: Record<string, MessageDescriptor | undefined> = {
    address: msg`Address`,
    addressblock: msg`Address block`,
    addressblockgroup: msg`Pool`,
    adminrole: msg`Admin role`,
    anchorenrollmentkey: msg`Anchor enrollment key`,
    backuppolicy: msg`Backup policy`,
    cluster: msg`Cluster`,
    firewallpolicy: msg`Firewall policy`,
    imagedefinition: msg`Image`,
    imagegroup: msg`Image group`,
    imageversion: msg`Image version`,
    iso: msg`ISO`,
    location: msg`Location`,
    node: msg`Node`,
    personalaccesstoken: msg`API token`,
    provisioner: msg`Provisioner`,
    relay: msg`Relay`,
    server: msg`Server`,
    serverpreset: msg`Server preset`,
    template: msg`Template`,
    templategroup: msg`Template group`,
    user: msg`User`,
    webhook: msg`Webhook`,
}

/** What a row acted on when the record is gone and only its model name is left. */
export const subjectTypeLabel = (type: string): string => {
    const label = subjectTypeLabels[type]

    return label ? i18n._(label) : type
}
