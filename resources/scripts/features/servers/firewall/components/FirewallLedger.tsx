import {
    type FirewallPolicy,
    type FirewallRule,
    type RuleDirection,
    type ServerFirewallPolicy,
    appendPosition,
    deleteRule,
    firewallQueries,
    isLogging,
    moveRule,
    reorderRules,
    ruleToFormValues,
    rulesInChain,
    setPolicyOn,
    updateRule,
    useFirewallOptions,
    useFirewallPolicies,
    useFirewallRules,
    willBlockSsh,
    withLogging,
    withPolicy,
} from '@/features/servers/firewall/api.ts'
import ChainSection from '@/features/servers/firewall/components/ChainSection.tsx'
import useUpdateFirewallOptions from '@/features/servers/firewall/use-update-options.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Card, CardContent } from '@/components/ui/Card'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

import RuleFormDialog from './RuleFormDialog.tsx'

interface Props {
    uuid: string
    /** False for a shared user who may only look. */
    canEdit: boolean
}

/**
 * The whole ruleset as one ledger: the inbound chain, the outbound chain, and
 * the policy that terminates each of them.
 *
 * There is no CardHeader on purpose. The page heading already names this, and
 * a third "Firewall" between the nav item and the H1 said nothing -- the space
 * goes to the two chain headings, which do carry information.
 */
const FirewallLedger = ({ uuid, canEdit }: Props) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const confirm = useConfirmationStore(state => state.confirm)
    const rulesQuery = useFirewallRules(uuid)
    const serverRules = rulesQuery.data

    /** A drop's ordering, shown until the write settles. See {@link onReorder}. */
    const [optimisticRules, setOptimisticRules] = useState<
        FirewallRule[] | null
    >(null)

    const rules = optimisticRules ?? serverRules
    const optionsQuery = useFirewallOptions(uuid)
    const options = optionsQuery.data
    const policiesQuery = useFirewallPolicies(uuid)
    const providerPolicies = policiesQuery.data

    const { mutate: toggleProviderPolicy, isPending: isTogglingPolicy } =
        useMutation({
            mutationFn: ({
                policy,
                isOn,
            }: {
                policy: ServerFirewallPolicy
                isOn: boolean
            }) => setPolicyOn(uuid, policy.uuid, isOn),
            onSuccess: () =>
                queryClient.invalidateQueries({
                    queryKey: firewallQueries.policies(uuid).queryKey,
                }),
            onError: error =>
                toast.add({
                    title: getApiErrorMessage(
                        error,
                        t`Couldn't change the policy.`
                    ),
                    type: 'error',
                }),
        })

    const [dialogOpen, setDialogOpen] = useState(false)
    const [editing, setEditing] = useState<FirewallRule | undefined>()
    const [creatingIn, setCreatingIn] = useState<RuleDirection>('in')

    const rulesKey = firewallQueries.rules(uuid).queryKey

    /*
     * Writes renumber positions, so anything patched into the cache has to
     * renumber them the same way Proxmox will -- see the reorder below, which
     * does exactly that rather than waiting for the refetch.
     *
     * Only the two queries carrying digests are awaited. Proxmox's digest locks
     * the whole VM firewall file, so a write sent before the previous one's new
     * digest is known gets refused; returning this from a mutation keeps it
     * pending, and the controls disabled, until that can no longer happen. Refs
     * and macros gate nothing and are cluster-level anyway, and the log is a
     * read of the node's syslog that rule writes do not change -- waiting on
     * any of them just made a one-bit switch feel broken.
     */
    const refreshConfig = () =>
        Promise.all([
            queryClient.invalidateQueries({
                queryKey: firewallQueries.options(uuid).queryKey,
            }),
            queryClient.invalidateQueries({ queryKey: rulesKey }),
        ])

    const { mutate: reorder, isPending: isReordering } = useMutation({
        mutationFn: ({
            from,
            to,
            digest,
        }: {
            from: number
            to: number
            digest: string | null
        }) => moveRule(uuid, from, to, digest),
        onError: e => {
            // Straight back to whatever Proxmox actually has -- the refetch in
            // onSettled confirms it a moment later.
            setOptimisticRules(null)

            toast.add({
                title: getApiErrorMessage(e, t`Couldn't reorder the rules`),
                type: 'error',
            })
        },
        onSettled: async () => {
            await refreshConfig()

            setOptimisticRules(null)
        },
    })

    /*
     * The rule lands where it was dropped, in the same commit dnd-kit clears
     * its drag transforms in.
     *
     * Held in React state rather than patched into the query cache, because the
     * cache is not fast enough to be part of that commit: react-query notifies
     * observers on its own scheduler, so a `setQueryData` in the drop handler
     * still repaints a frame later. That frame showed the transforms gone and
     * the old order still in place -- the rows sprang home and then their text
     * swapped underneath them. A plain setState in the same event handler
     * batches with dnd-kit's own, so no frame is ever painted mid-move.
     *
     * Dropped again in `onSettled`, once the refetch has landed the server's
     * ordering -- so the override never gives way to a stale list.
     */
    const onReorder = (from: number, to: number, digest: string | null) => {
        setOptimisticRules(current =>
            reorderRules(current ?? rules ?? [], from, to)
        )

        reorder({ from, to, digest })
    }

    const { mutate: toggle, isPending: isToggling } = useMutation({
        mutationFn: ({
            rule,
            enabled,
        }: {
            rule: FirewallRule
            enabled: boolean
        }) =>
            updateRule(uuid, rule.position!, {
                ...ruleToFormValues(rule),
                enabled,
            }),
        // The switch moves on click rather than a round-trip later. Turning a
        // rule off is a full rule PUT to Proxmox, and rendering the old state
        // until that came back read as the control not working at all.
        onMutate: async ({ rule, enabled }) => {
            await queryClient.cancelQueries({ queryKey: rulesKey })

            const previous = queryClient.getQueryData<FirewallRule[]>(rulesKey)

            queryClient.setQueryData<FirewallRule[]>(rulesKey, current =>
                current?.map(item =>
                    item.position === rule.position
                        ? { ...item, isEnabled: enabled }
                        : item
                )
            )

            return { previous }
        },
        onError: (e, _variables, context) => {
            if (context?.previous) {
                queryClient.setQueryData(rulesKey, context.previous)
            }

            toast.add({
                title: getApiErrorMessage(e, t`Couldn't update the rule`),
                type: 'error',
            })
        },
        onSettled: refreshConfig,
    })

    const { mutate: remove } = useMutation({
        mutationFn: (rule: FirewallRule) =>
            deleteRule(uuid, rule.position!, rule.digest),
        onSuccess: () => {
            toast.add({ title: t`Rule deleted`, type: 'success' })
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't delete the rule`),
                type: 'error',
            }),
        onSettled: refreshConfig,
    })

    // The policy and its logging switch save on change rather than through a
    // dirty footer: each is a single choice with an immediate, visible effect,
    // and a Save button beside one select is a step that only ever gets in the
    // way. The lockout confirmation below is the one place a change is worth
    // stopping for.
    const { mutate: saveOptions, isPending: isSavingOptions } =
        useUpdateFirewallOptions(uuid)

    const onPolicyChange = async (
        direction: RuleDirection,
        policy: FirewallPolicy
    ) => {
        if (!options) return

        if (direction === 'in' && willBlockSsh(policy, rules ?? [])) {
            const confirmed = await confirm({
                title: t`This will cut off SSH`,
                description: t`No enabled rule allows inbound traffic on port 22, so once the default policy changes you will not be able to reach this server over SSH. The console will still work.`,
                confirmText: t`Apply anyway`,
                confirmButton: { variant: 'destructive' },
            })

            if (!confirmed) return
        }

        saveOptions(withPolicy(options, direction, policy))
    }

    const onLoggingChange = (direction: RuleDirection, enabled: boolean) => {
        if (!options) return

        saveOptions(withLogging(options, direction, enabled))
    }

    const onDelete = async (rule: FirewallRule) => {
        const comment = rule.comment && isolate(rule.comment)
        const confirmed = await confirm({
            title: t`Delete rule`,
            description: comment
                ? t`"${comment}" will stop being enforced immediately.`
                : t`This rule will stop being enforced immediately.`,
            confirmText: t`Delete`,
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) remove(rule)
    }

    const openCreate = (direction: RuleDirection) => {
        setEditing(undefined)
        setCreatingIn(direction)
        setDialogOpen(true)
    }

    const openEdit = (rule: FirewallRule) => {
        setEditing(rule)
        setDialogOpen(true)
    }

    // All three, or none: without the options every chain would read as
    // accepting, and without the policies the provider's rules would be missing.
    const failed = [rulesQuery, optionsQuery, policiesQuery].filter(
        query => query.isError && !query.data
    )

    if (failed.length > 0) {
        return (
            <Card>
                <CardContent>
                    <CollectionErrorState
                        error={failed[0].error}
                        onRetry={() => failed.forEach(query => query.refetch())}
                    />
                </CardContent>
            </Card>
        )
    }

    if (!rules || !options || !providerPolicies) {
        return <Skeleton className={'h-64 w-full rounded-xl'} />
    }

    const chainProps = (direction: RuleDirection) => ({
        direction,
        rules: rulesInChain(rules, direction),
        providerPolicies,
        policy:
            direction === 'in' ? options.inboundPolicy : options.outboundPolicy,
        isLoggingUnmatched: isLogging(
            direction === 'in'
                ? options.inboundLogLevel
                : options.outboundLogLevel
        ),
        canEdit,
        isSaving: isSavingOptions,
        isMutating: isReordering || isToggling || isTogglingPolicy,
        onAdd: () => openCreate(direction),
        onEdit: openEdit,
        onDelete,
        onToggle: (rule: FirewallRule, enabled: boolean) =>
            toggle({ rule, enabled }),
        onReorder,
        onPolicyChange: (policy: FirewallPolicy) =>
            onPolicyChange(direction, policy),
        onLoggingChange: (enabled: boolean) =>
            onLoggingChange(direction, enabled),
        onProviderPolicyToggle: (policy: ServerFirewallPolicy, isOn: boolean) =>
            toggleProviderPolicy({ policy, isOn }),
    })

    return (
        <>
            {options.isEnforced === false && (
                <Alert variant={'warning'}>
                    <AlertTitle>
                        <Trans>Firewall not enforced</Trans>
                    </AlertTitle>
                    <AlertDescription>
                        <Trans>
                            These rules and policies don't apply until your
                            provider turns on the firewall for this server's
                            node.
                        </Trans>
                    </AlertDescription>
                </Alert>
            )}

            {/* divide-y draws the seam between the two chains, so the dialog
                stays outside the card rather than counting as a third one. */}
            <Card>
                <CardContent variant={'flush'} className={'divide-y'}>
                    <ChainSection {...chainProps('in')} />
                    <ChainSection {...chainProps('out')} />
                </CardContent>
            </Card>

            <RuleFormDialog
                uuid={uuid}
                rule={editing}
                defaultDirection={creatingIn}
                position={
                    editing ? undefined : appendPosition(rules, creatingIn)
                }
                open={dialogOpen}
                onOpenChange={setDialogOpen}
            />
        </>
    )
}

export default FirewallLedger
