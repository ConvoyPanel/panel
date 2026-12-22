import type { PaginatedResponse } from '@/lib/api'

/** A minted application (panel-wide) API token, as returned by the admin token API. */
export type ApiKey = App.Data.User.ApiKeyData

export type PaginatedApiKeys = PaginatedResponse<ApiKey>

/**
 * The resource-scoped ability vocabulary for the application API. Mirrors
 * `App\Support\Api\TokenAbilities::RESOURCES` on the backend — keep in sync.
 */
export const TOKEN_RESOURCES = [
    'overview',
    'version',
    'audit-logs',
    'nodes',
    'clusters',
    'storages',
    'servers',
    'server-presets',
    'backups',
    'backup-policies',
    'firewall-policies',
    'address-block-groups',
    'images',
    'image-groups',
    'provisioners',
    'isos',
    'users',
    'admin-roles',
    'anchors',
    'relays',
    'settings',
] as const

export type TokenResource = (typeof TOKEN_RESOURCES)[number]

/** Per-resource access level chosen in the ability picker. */
export type ResourceAccess = 'none' | 'read' | 'write'

/** Human labels for each resource, for the ability picker. */
export const resourceLabels: Record<TokenResource, string> = {
    'overview': 'Overview',
    'version': 'Updates',
    'audit-logs': 'Audit log',
    'nodes': 'Nodes',
    'clusters': 'Clusters',
    'storages': 'Storage',
    'servers': 'Servers',
    'server-presets': 'Server presets',
    'backups': 'Backups',
    'backup-policies': 'Backup policies',
    'firewall-policies': 'Firewall policies',
    'address-block-groups': 'IP address blocks',
    'images': 'Image uploads',
    'image-groups': 'Images',
    'provisioners': 'Provisioners',
    'isos': 'ISOs',
    'users': 'Users',
    'admin-roles': 'Admin roles',
    'anchors': 'Anchors',
    'relays': 'Relays',
    'settings': 'Settings',
}

/**
 * Turn a per-resource access map (plus the full-access toggle) into the backend
 * ability list: `*` for full access, else `{resource}:read` / `{resource}:write`
 * (write implies read) for each non-`none` resource.
 */
export const buildAbilities = (
    fullAccess: boolean,
    scopes: Record<string, ResourceAccess>
): string[] => {
    if (fullAccess) {
        return ['*']
    }

    return TOKEN_RESOURCES.flatMap(resource => {
        const access = scopes[resource] ?? 'none'
        return access === 'none' ? [] : [`${resource}:${access}`]
    })
}

/** A compact human summary of a token's granted abilities, for the list. */
export const summarizeAbilities = (abilities: string[]): string => {
    if (abilities.includes('*')) {
        return 'Full access'
    }

    if (abilities.length === 0) {
        return 'No access'
    }

    if (abilities.length <= 2) {
        return abilities.join(', ')
    }

    return `${abilities.length} abilities`
}

/** A deliberately compact summary; the table never renders an entire long allowlist. */
export const summarizeAllowedNetworks = (networks: string[]): string => {
    if (networks.length === 0) {
        return 'Unrestricted'
    }

    if (networks.length === 1) {
        return networks[0]
    }

    return `${networks.length} addresses/ranges`
}
