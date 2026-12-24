import type { PaginatedResult } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg, plural, t } from '@lingui/core/macro'

/** A minted application (panel-wide) API token, as returned by the admin token API. */
export type ApiKey = App.Data.User.ApiKeyData

export type PaginatedApiKeys = PaginatedResult<ApiKey>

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
export const resourceLabels: Record<TokenResource, MessageDescriptor> = {
    'overview': msg`Overview`,
    'version': msg`Updates`,
    'audit-logs': msg`Audit log`,
    'nodes': msg`Nodes`,
    'clusters': msg`Clusters`,
    'storages': msg`Storage`,
    'servers': msg`Servers`,
    'server-presets': msg`Server presets`,
    'backups': msg`Backups`,
    'backup-policies': msg`Backup policies`,
    'firewall-policies': msg`Firewall policies`,
    'address-block-groups': msg`IP address blocks`,
    'images': msg`Image uploads`,
    'image-groups': msg`Images`,
    'provisioners': msg`Provisioners`,
    'isos': msg`ISOs`,
    'users': msg`Users`,
    'admin-roles': msg`Admin roles`,
    'anchors': msg`Anchors`,
    'relays': msg`Relays`,
    'settings': msg`Settings`,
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
        return t`Full access`
    }

    if (abilities.length === 0) {
        return t`No access`
    }

    if (abilities.length <= 2) {
        return abilities.join(', ')
    }

    const count = abilities.length

    return plural(count, { one: '# ability', other: '# abilities' })
}

/** A deliberately compact summary; the table never renders an entire long allowlist. */
export const summarizeAllowedNetworks = (networks: string[]): string => {
    if (networks.length === 0) {
        return t`Unrestricted`
    }

    if (networks.length === 1) {
        return networks[0]
    }

    const count = networks.length

    return plural(count, {
        one: '# address/range',
        other: '# addresses/ranges',
    })
}
