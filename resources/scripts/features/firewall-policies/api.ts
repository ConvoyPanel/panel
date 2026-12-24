import {
    refineTarget,
    targetShape,
    toTargetPayload,
} from '@/features/policies/target.ts'
import { addressProblem } from '@/utils/firewall-rule.ts'
import FirewallPolicyController from '@/wayfinder/actions/App/Http/Controllers/Admin/FirewallPolicyController'
import { t } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'

// Served on the panel (`/api/admin`) and the Application API
// (`/api/application`), so Wayfinder emits URI-keyed dictionaries; the panel
// uses the admin URIs.
const indexRoute =
    FirewallPolicyController.index['/api/admin/firewall-policies']
const storeRoute =
    FirewallPolicyController.store['/api/admin/firewall-policies']
const updateRoute =
    FirewallPolicyController.update[
        '/api/admin/firewall-policies/{firewall_policy}'
    ]
const destroyRoute =
    FirewallPolicyController.destroy[
        '/api/admin/firewall-policies/{firewall_policy}'
    ]

type RawPolicy = App.Data.Server.Firewall.FirewallPolicyData

export type FirewallPolicy = Omit<RawPolicy, 'createdAt'> & {
    createdAt: Date
}
export type FirewallPolicyRule = App.Data.Server.Firewall.FirewallPolicyRuleData
export type FirewallPolicyServer =
    App.Data.Server.Firewall.FirewallPolicyServerData

/** A cluster with the datacenter firewall off where a policy covers servers. */
export interface UnenforcedCluster {
    clusterId: number
    name: string
    nodeId: number
    serverCount: number
}

interface IndexResponse extends DataResponse<RawPolicy[]> {
    meta: { unenforced: UnenforcedCluster[] }
}

interface PolicyList {
    /** In the order their rules are checked. */
    policies: FirewallPolicy[]
    unenforced: UnenforcedCluster[]
}

const toPolicy = (raw: RawPolicy): FirewallPolicy => ({
    ...raw,
    createdAt: new Date(raw.createdAt),
})

export const firewallPolicyQueries = {
    all: () => ['admin', 'firewall-policies'] as const,

    /** Every policy, or the ones that cover a node. */
    list: (nodeId?: number) =>
        queryOptions({
            queryKey: [
                ...firewallPolicyQueries.all(),
                'list',
                nodeId ?? null,
            ] as const,
            queryFn: async (): Promise<PolicyList> => {
                const res = await apiFetch<IndexResponse>(indexRoute(), {
                    params: nodeId ? { 'filter[node_id]': nodeId } : {},
                })

                return {
                    policies: res.data.map(toPolicy),
                    unenforced: res.meta.unenforced,
                }
            },
        }),
}

export const useFirewallPolicies = (nodeId?: number) =>
    useQuery(firewallPolicyQueries.list(nodeId))

export const policyRuleSchema = z.object({
    direction: z.enum(['in', 'out']),
    action: z.enum(['ACCEPT', 'DROP', 'REJECT']),
    protocol: z
        .string()
        .trim()
        .max(32, { error: () => t`Must be at most 32 characters` }),
    port: z
        .string()
        .trim()
        .max(512, { error: () => t`Must be at most 512 characters` }),
    address: z
        .string()
        .trim()
        .max(512, { error: () => t`Must be at most 512 characters` })
        .superRefine((value, ctx) => {
            const message = addressProblem(value)
            if (message) ctx.addIssue({ code: 'custom', message })
        }),
    comment: z
        .string()
        .trim()
        .max(255, { error: () => t`Must be at most 255 characters` }),
})

export type PolicyRuleForm = z.input<typeof policyRuleSchema>

export const firewallPolicySchema = z
    .object({
        name: z
            .string()
            .trim()
            .min(1, { error: () => t`Required` })
            .max(40, { error: () => t`Must be at most 40 characters` }),
        ...targetShape,
        rules: z
            .array(policyRuleSchema)
            .min(1, { error: () => t`Add at least one rule` })
            .max(50, { error: () => t`Use at most 50 rules` }),
        clientsCanDisable: z.boolean(),
        clientNote: z
            .string()
            .trim()
            .max(255, { error: () => t`Must be at most 255 characters` }),
        exemptServers: z.array(
            z.object({
                uuid: z.string(),
                name: z.string(),
                hostname: z.string(),
            })
        ),
    })
    .superRefine(refineTarget)

export type FirewallPolicyForm = z.input<typeof firewallPolicySchema>

export const blankRule = (): PolicyRuleForm => ({
    direction: 'out',
    action: 'DROP',
    protocol: 'tcp',
    port: '',
    address: '',
    comment: '',
})

/** A stored rule as the form edits it: the far end's address and port. */
export const ruleToForm = (rule: FirewallPolicyRule): PolicyRuleForm => ({
    direction: rule.direction,
    action: rule.action,
    protocol: rule.protocol ?? '',
    port: rule.destinationPort ?? '',
    address:
        (rule.direction === 'in'
            ? rule.sourceAddress
            : rule.destinationAddress) ?? '',
    comment: rule.comment ?? '',
})

const blankToNull = (value: string) =>
    value.trim() === '' ? null : value.trim()

const toRulePayload = (rule: PolicyRuleForm) => ({
    direction: rule.direction,
    action: rule.action,
    is_enabled: true,
    protocol: blankToNull(rule.protocol),
    destination_port: blankToNull(rule.port),
    [rule.direction === 'in' ? 'source_address' : 'destination_address']:
        blankToNull(rule.address),
    comment: blankToNull(rule.comment),
})

const toPayload = (values: FirewallPolicyForm) => ({
    name: values.name,
    ...toTargetPayload(values),
    rules: values.rules.map(toRulePayload),
    clients_can_disable: values.clientsCanDisable,
    client_note: blankToNull(values.clientNote),
    // A server leaves a policy for tagged servers by losing the tag.
    ...(values.target !== 'servers' && {
        exempt_servers: values.exemptServers.map(server => server.uuid),
    }),
})

export const createFirewallPolicy = async (values: FirewallPolicyForm) =>
    toPolicy(
        (
            await apiFetch<DataResponse<RawPolicy>>(storeRoute(), {
                body: toPayload(values),
            })
        ).data
    )

export const updateFirewallPolicy = async (
    uuid: string,
    values: FirewallPolicyForm | { is_enabled: boolean }
) =>
    toPolicy(
        (
            await apiFetch<DataResponse<RawPolicy>>(updateRoute(uuid), {
                body: 'name' in values ? toPayload(values) : values,
            })
        ).data
    )

/** Pauses or resumes a policy, with its switch moving right away. */
export const toggleFirewallPolicy = async (
    uuid: string,
    isEnabled: boolean
) => {
    const queryKey = [...firewallPolicyQueries.all(), 'list']
    await queryClient.cancelQueries({ queryKey })
    const previous = queryClient.getQueriesData<PolicyList>({ queryKey })

    queryClient.setQueriesData<PolicyList>(
        { queryKey },
        list =>
            list && {
                ...list,
                policies: list.policies.map(policy =>
                    policy.uuid === uuid ? { ...policy, isEnabled } : policy
                ),
            }
    )

    try {
        await updateFirewallPolicy(uuid, { is_enabled: isEnabled })
    } catch (e) {
        previous.forEach(([key, list]) => queryClient.setQueryData(key, list))
        throw e
    } finally {
        void refreshFirewallPolicies()
    }
}

export const deleteFirewallPolicy = (uuid: string) =>
    apiFetch<void>(destroyRoute(uuid))

export const refreshFirewallPolicies = () =>
    queryClient.invalidateQueries({ queryKey: firewallPolicyQueries.all() })

/** What a rule matches, in a few words: `tcp 25, 465, 587`, `udp`, `any`. */
export const describePolicyRule = (rule: FirewallPolicyRule): string => {
    if (rule.macro) return rule.macro

    const protocol = rule.protocol?.toLowerCase()
    const ports = rule.destinationPort?.split(',').join(', ')

    if (protocol && ports) return `${protocol} ${ports}`
    if (protocol) return protocol
    if (ports) return t`port ${ports}`

    return t`any`
}
