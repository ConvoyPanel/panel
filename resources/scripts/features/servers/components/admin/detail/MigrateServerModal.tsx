import { serverQueries } from '@/features/servers/admin/api.ts'
import {
    type MigrationAddress,
    type MigrationCandidate,
    type MigrationTransport,
    candidateKey,
    migrateServer,
    migrationQueries,
    useMigrationPlan,
    useMigrationPreview,
} from '@/features/servers/admin/migration.ts'
import { describeMigrationBlock } from '@/features/servers/flag-copy.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg, plural, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import {
    IconArrowRight,
    IconDisc,
    IconExclamationCircle,
    IconServer2,
} from '@tabler/icons-react'
import byteSize from 'byte-size'
import { useEffect, useId, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldLabel,
    FieldTitle,
} from '@/components/ui/Field'
import { NoticeLine } from '@/components/ui/Notice'
import { RadioGroup, RadioGroupItem } from '@/components/ui/RadioGroup'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

interface Props {
    server: Server
}

/** The verdict as a chip: the same three words every row uses. */
const VerdictBadge = ({ candidate }: { candidate: MigrationCandidate }) => {
    if (candidate.disposition === 'preserve') {
        return (
            <Badge variant={'secondary'}>
                <Trans>Keeps its addresses</Trans>
            </Badge>
        )
    }

    if (candidate.disposition === 'reallocate') {
        return (
            <Badge variant={'outline'}>
                <Trans>Gets new addresses</Trans>
            </Badge>
        )
    }

    return (
        <Badge variant={'outline'}>
            <Trans>Unavailable</Trans>
        </Badge>
    )
}

const AddressList = ({ addresses }: { addresses: MigrationAddress[] }) => (
    <ul className={'space-y-0.5 font-mono text-xs'}>
        {addresses.map(address => (
            <li key={address.id}>
                {address.ip}/{address.prefixLength}
                <span className={'text-muted-foreground ml-2 font-sans'}>
                    {address.poolName}
                </span>
            </li>
        ))}
    </ul>
)

/**
 * What picking this node costs, in the place the picking happens.
 *
 * The Anchor transport copies the whole disk between two nodes with the guest
 * down for all of it, and that is not something to find out from a progress
 * bar. The estimate is the server's provisioned disk, which is the number the
 * panel actually has; the archive is compressed, so the real figure is lower.
 */
const cost = (candidate: MigrationCandidate): string => {
    if (candidate.transport === 'anchor') {
        const { value, unit } = byteSize(
            candidate.estimatedTransferBytes ?? 0,
            { units: 'iec', precision: 0 }
        )
        const size = `${value} ${unit}`

        return candidate.estimatedTransferBytes
            ? t`Stopped and copied across, up to ${size}`
            : t`Stopped and copied across`
    }

    return candidate.canMigrateOnline
        ? t`Moves without stopping`
        : t`Stops and restarts`
}

/** Named only on a node listed once per transport, where the rows need telling apart. */
const transportLabels: Record<MigrationTransport, MessageDescriptor> = {
    cluster: msg`Proxmox migration`,
    anchor: msg`Anchor copy`,
}

const NodeChoice = ({
    candidate,
    showTransport,
}: {
    candidate: MigrationCandidate
    showTransport: boolean
}) => {
    const { i18n } = useLingui()
    const id = useId()
    const blocked = candidate.disposition === 'blocked'
    const transport = showTransport
        ? i18n._(transportLabels[candidate.transport])
        : null

    return (
        <FieldLabel htmlFor={id} data-disabled={blocked}>
            <Field orientation={'horizontal'}>
                <RadioGroupItem
                    id={id}
                    value={candidateKey(candidate)}
                    disabled={blocked}
                />
                <FieldContent>
                    <FieldTitle>
                        {candidate.nodeName}
                        <VerdictBadge candidate={candidate} />
                    </FieldTitle>
                    <FieldDescription>
                        {(candidate.blockedReason
                            ? [transport, candidate.blockedReason]
                            : [
                                  transport,
                                  candidate.nodeTags.join(', '),
                                  candidate.bridgeName,
                                  cost(candidate),
                              ]
                        )
                            .filter(Boolean)
                            .join(' · ')}
                    </FieldDescription>
                </FieldContent>
            </Field>
        </FieldLabel>
    )
}

/** The backups the picked node can't read, such as those on a disk of this one. */
const backupsLeftBehind = (count: number, nodeName: string) => {
    const node = isolate(nodeName)

    return plural(count, {
        one: `# backup stays on ${node}. It can't be restored after the move, only deleted.`,
        other: `# backups stay on ${node}. They can't be restored after the move, only deleted.`,
    })
}

/**
 * Picks a destination node and says what it does to the server's addresses
 * before anything is committed.
 *
 * The disposition is the panel's answer, not the operator's: Convoy records
 * which pools a bridge fronts, so "the IP follows" is a question it can answer,
 * and a reallocation is shown as the concrete addresses the server would lose
 * and gain rather than as a warning to interpret.
 */
const MigrateServerModal = ({ server }: Props) => {
    const [open, setOpen] = useState(false)
    const [picked, setPicked] = useState<string | null>(null)
    // An install, a restore or another migration owns the guest's config while
    // it runs; the API refuses anyway, and a button that always errors is worse
    // than one that is plainly unavailable. Before the first install there is no
    // guest to move.
    const busy =
        server.lifecycle === ServerLifecycle.DeferredOsSelection ||
        server.lifecycle === ServerLifecycle.InstallFailed ||
        server.lifecycle === ServerLifecycle.Installing ||
        server.lifecycle === ServerLifecycle.RestoringBackup ||
        server.lifecycle === ServerLifecycle.Migrating ||
        server.lifecycle === ServerLifecycle.Deleting
    const blockedReason = server.isNodeUnreachable
        ? t`The server's node can't be reached, so nothing can be moved off it.`
        : describeMigrationBlock(server.flagReason)
    const [acknowledged, setAcknowledged] = useState(false)
    const acknowledgeId = useId()

    const {
        data: plan,
        isPending,
        isError,
        error,
    } = useMigrationPlan(open ? server.uuid : null)

    const candidate = plan?.candidates.find(row => candidateKey(row) === picked)
    const reallocates = candidate?.disposition === 'reallocate'
    // A member of the cluster can be listed twice, once per transport.
    const listedTwice = new Set(
        (plan?.candidates ?? [])
            .map(row => row.nodeId)
            .filter((id, index, ids) => ids.indexOf(id) !== index)
    )

    // Only a reallocation has addresses to resolve, and only a copy by Anchor
    // needs room on the nodes' system disks. Finding out costs more calls to
    // the nodes, and any other pick has everything it needs in the plan.
    const needsPreview =
        candidate !== undefined &&
        (reallocates ||
            (candidate.transport === 'anchor' &&
                candidate.disposition !== 'blocked'))
    const { data: preview, isFetching: previewing } = useMigrationPreview(
        open && needsPreview ? server.uuid : null,
        needsPreview ? candidate.nodeId : null,
        needsPreview ? candidate.transport : null
    )
    const space = needsPreview && !previewing ? preview?.space : null

    // Every pick is a different set of addresses, so the acknowledgement it
    // covers is gone the moment the destination changes.
    useEffect(() => setAcknowledged(false), [picked])

    const serverName = server.name
    const nodeName = candidate?.nodeName
    const devices = plan?.localResources.join(', ')

    const short = reallocates && preview?.isShortOnAddresses === true
    const ready =
        candidate !== undefined &&
        candidate.disposition !== 'blocked' &&
        !short &&
        !space?.refusal &&
        (!needsPreview || !previewing) &&
        (!reallocates || acknowledged)

    const [state, submit] = useAsyncFunction(async () => {
        if (candidate === undefined) return

        try {
            await migrateServer(server.uuid, candidate, acknowledged)

            await queryClient.invalidateQueries({
                queryKey: serverQueries.all(),
            })
            await queryClient.invalidateQueries({
                queryKey: migrationQueries.all(),
            })

            toast.add({ title: t`Migration started`, type: 'success' })
            setOpen(false)
            setPicked(null)
        } catch (e) {
            toast.add({
                title: t`Could not start the migration`,
                description:
                    e instanceof Error
                        ? e.message
                        : t`Proxmox refused the move.`,
                type: 'error',
            })
            throw e
        }
    })

    if (blockedReason && !open) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    {/* aria-disabled rather than disabled: a disabled button
                        gets no pointer events, so the reason would never show. */}
                    <Button
                        variant={'outline'}
                        aria-disabled
                        className={
                            'aria-disabled:bg-tray aria-disabled:text-placeholder aria-disabled:pointer-events-auto aria-disabled:cursor-not-allowed aria-disabled:shadow-[inset_0_0_0_1px_var(--hairline)]'
                        }
                        onClick={event => event.preventDefault()}
                    >
                        <IconArrowRight className={'size-4'} />
                        <Trans>Migrate</Trans>
                    </Button>
                </TooltipTrigger>
                <TooltipContent>{blockedReason}</TooltipContent>
            </Tooltip>
        )
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={next => {
                setOpen(next)
                if (!next) setPicked(null)
            }}
        >
            <ResponsiveDialogTrigger
                render={
                    <Button variant={'outline'} disabled={busy}>
                        <IconArrowRight className={'size-4'} />
                        <Trans>Migrate</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>
                            Migrate <bdi>{serverName}</bdi>
                        </Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody className={'space-y-4'}>
                    {isPending && (
                        <div className={'space-y-2'}>
                            <Skeleton className={'h-16 w-full'} />
                            <Skeleton className={'h-16 w-full'} />
                        </div>
                    )}

                    {isError && (
                        <Alert variant={'destructive'}>
                            <IconExclamationCircle className={'size-4'} />
                            <AlertDescription>
                                {getApiErrorMessage(
                                    error,
                                    t`Couldn't ask Proxmox where this server can go. Check that its node is reachable, then try again.`
                                )}
                            </AlertDescription>
                        </Alert>
                    )}

                    {plan?.emptyReason && (
                        <SimpleEmptyState
                            className={'py-6'}
                            icon={IconServer2}
                            illustration={'migrate'}
                            title={t`Nowhere to migrate to`}
                            description={plan.emptyReason}
                        />
                    )}

                    {plan && plan.localResources.length > 0 && (
                        <Alert variant={'destructive'}>
                            <IconExclamationCircle className={'size-4'} />
                            <AlertDescription>
                                <Trans>
                                    Proxmox will not move this guest while{' '}
                                    {devices} is passed through to it.
                                </Trans>
                            </AlertDescription>
                        </Alert>
                    )}

                    {plan && plan.candidates.length > 0 && (
                        <RadioGroup
                            // The cards' outline is outside their box, and the
                            // drawer cuts off what is above its first one.
                            className={'gap-2 pt-px'}
                            value={picked ?? ''}
                            onValueChange={value => setPicked(String(value))}
                        >
                            {plan.candidates.map(row => (
                                <NodeChoice
                                    key={candidateKey(row)}
                                    candidate={row}
                                    showTransport={listedTwice.has(row.nodeId)}
                                />
                            ))}
                        </RadioGroup>
                    )}

                    {plan &&
                        candidate &&
                        candidate.disposition !== 'blocked' &&
                        candidate.backupsLeftBehind > 0 && (
                            <NoticeLine>
                                {backupsLeftBehind(
                                    candidate.backupsLeftBehind,
                                    plan.sourceNodeName
                                )}
                            </NoticeLine>
                        )}

                    {candidate &&
                        candidate.disposition !== 'blocked' &&
                        plan?.transportsEjectingMedia.includes(
                            candidate.transport
                        ) && (
                            <Alert>
                                <IconDisc className={'size-4'} />
                                <AlertDescription>
                                    <Trans>
                                        The mounted ISO is ejected before the
                                        move. It stays in the library, so it can
                                        be mounted again afterwards.
                                    </Trans>
                                </AlertDescription>
                            </Alert>
                        )}

                    {(space?.refusal || space?.warning) && (
                        <Alert
                            variant={space.refusal ? 'destructive' : 'warning'}
                        >
                            <AlertDescription>
                                {space.refusal ?? space.warning}
                            </AlertDescription>
                        </Alert>
                    )}

                    {reallocates && previewing && (
                        <Skeleton className={'h-24 w-full'} />
                    )}

                    {reallocates && preview && !previewing && (
                        <div
                            className={
                                'space-y-3 rounded-lg border p-3 text-sm'
                            }
                        >
                            {short ? (
                                <p className={'text-destructive'}>
                                    <Trans>
                                        {nodeName} no longer has enough free
                                        addresses to replace this server's.
                                    </Trans>
                                </p>
                            ) : (
                                <>
                                    <dl className={'space-y-2'}>
                                        <dt
                                            className={
                                                'text-muted-foreground text-xs'
                                            }
                                        >
                                            <Trans>Releases</Trans>
                                        </dt>
                                        <dd>
                                            <AddressList
                                                addresses={preview.released}
                                            />
                                        </dd>
                                        <dt
                                            className={
                                                'text-muted-foreground text-xs'
                                            }
                                        >
                                            <Trans>Gets</Trans>
                                        </dt>
                                        <dd>
                                            <AddressList
                                                addresses={preview.allocated}
                                            />
                                        </dd>
                                    </dl>
                                    <Field orientation={'horizontal'}>
                                        <Checkbox
                                            id={acknowledgeId}
                                            checked={acknowledged}
                                            onCheckedChange={next =>
                                                setAcknowledged(Boolean(next))
                                            }
                                        />
                                        <FieldContent>
                                            <FieldLabel htmlFor={acknowledgeId}>
                                                <Trans>
                                                    The guest's IP address
                                                    changes
                                                </Trans>
                                            </FieldLabel>
                                            <FieldDescription>
                                                <Trans>
                                                    It is stopped, moved, and
                                                    started again on the new
                                                    address. Anything pointing
                                                    at the old one stops
                                                    working.
                                                </Trans>
                                            </FieldDescription>
                                        </FieldContent>
                                    </Field>
                                </>
                            )}
                        </div>
                    )}
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter className={'mt-4'}>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'} type={'button'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button
                        disabled={!ready || state.loading}
                        loading={state.loading || (needsPreview && previewing)}
                        onClick={() => submit()}
                    >
                        <Trans>Migrate</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default MigrateServerModal
