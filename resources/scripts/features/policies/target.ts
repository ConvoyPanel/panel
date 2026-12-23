import { t } from '@lingui/core/macro'
import { z } from 'zod'

/**
 * Who a policy covers: every server, the servers on nodes with all of its
 * tags, or the servers with all of its tags. Firewall and backup policies
 * share it.
 */
export type PolicyTargetKind = 'all' | 'nodes' | 'servers'

/** The fields of a policy, as the API sends them. */
interface PolicyTarget {
    appliesToAllNodes: boolean
    nodeTags: string[]
    serverTags: string[]
}

export const targetKind = (policy: PolicyTarget): PolicyTargetKind =>
    policy.appliesToAllNodes
        ? 'all'
        : policy.serverTags.length > 0
          ? 'servers'
          : 'nodes'

const rank: Record<PolicyTargetKind, number> = { servers: 0, nodes: 1, all: 2 }

/** Tagged servers, then tagged nodes, then all: the order Proxmox checks them in. */
export const narrowestFirst = <T extends PolicyTarget>(policies: T[]): T[] =>
    [...policies].sort((a, b) => rank[targetKind(a)] - rank[targetKind(b)])

const tagPattern = /^[a-z0-9][a-z0-9-]{0,62}$/

/** What is wrong with a list of tags, or null. The API checks the same things. */
export const tagsProblem = (tags: string[]): string | null =>
    tags.length > 32
        ? t`Use at most 32 tags`
        : !tags.every(tag => tagPattern.test(tag))
          ? t`Tags can only use lowercase letters, digits and hyphens`
          : null

export const targetShape = {
    target: z.enum(['all', 'nodes', 'servers']),
    nodeTags: z.array(z.string()),
    serverTags: z.array(z.string()),
}

type TargetForm = z.input<z.ZodObject<typeof targetShape>>

export const refineTarget = (value: TargetForm, ctx: z.RefinementCtx) => {
    if (value.target === 'all') return

    const field = value.target === 'nodes' ? 'nodeTags' : 'serverTags'
    const message =
        value[field].length === 0
            ? t`Add at least one tag`
            : tagsProblem(value[field])

    if (message) ctx.addIssue({ code: 'custom', path: [field], message })
}

/** A new policy's target. From a node's page it starts with that node's tags. */
export const blankTarget = (nodeTags?: string[]): TargetForm => ({
    target: nodeTags === undefined ? 'all' : 'nodes',
    nodeTags: nodeTags ?? [],
    serverTags: [],
})

export const targetToForm = (policy: PolicyTarget): TargetForm => ({
    target: targetKind(policy),
    nodeTags: policy.nodeTags,
    serverTags: policy.serverTags,
})

export const toTargetPayload = (values: TargetForm) => ({
    applies_to_all_nodes: values.target === 'all',
    ...(values.target === 'nodes' && { node_tags: values.nodeTags }),
    ...(values.target === 'servers' && { server_tags: values.serverTags }),
})
