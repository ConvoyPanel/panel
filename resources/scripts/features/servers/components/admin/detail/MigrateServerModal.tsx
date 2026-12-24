import { serverQueries } from '@/features/servers/admin/api.ts'
import {
    type MigrationCandidate,
    type MigrationPlacement,
    type MigrationTransport,
    candidateKey,
    migrateServer,
    migrationQueries,
    useMigrationPlan,
    useMigrationPreview,
} from '@/features/servers/admin/migration.ts'
import DestinationSelect from '@/features/servers/components/admin/migration/DestinationSelect.tsx'
import MoveFields from '@/features/servers/components/admin/migration/MoveFields.tsx'
import WhatChanges from '@/features/servers/components/admin/migration/WhatChanges.tsx'
import { describeMigrationBlock } from '@/features/servers/flag-copy.ts'
import { formatBytes } from '@/features/servers/storage/api.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg, plural, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import {
    IconArrowRight,
    IconExclamationCircle,
    IconServer2,
} from '@tabler/icons-react'
import { useEffect, useId, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { Field, FieldLabel } from '@/components/ui/Field'
import { NoticeLine } from '@/components/ui/Notice'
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

/** One line about a node: its tags, the room it has, what the move costs. */
const facts = (candidate: MigrationCandidate, isRunning: boolean): string => {
    const free =
        candidate.storageFreeBytes === null
            ? null
            : formatBytes(candidate.storageFreeBytes, 0)
    const downtime = () => {
        if (candidate.transport === 'anchor') return t`Off while it’s copied`

        return candidate.canMigrateOnline
            ? t`Moves without stopping`
            : t`Stops and starts again`
    }

    return [
        candidate.nodeTags.join(', '),
        free && t`${free} free`,
        isRunning && downtime(),
    ]
        .filter(Boolean)
        .join(' · ')
}

/** Named only on a node listed once per transport, where the rows need telling apart. */
const transportLabels: Record<MigrationTransport, MessageDescriptor> = {
    cluster: msg`Proxmox migration`,
    anchor: msg`Anchor copy`,
}

const NOWHERE: MigrationPlacement = { storageId: null, networkId: null }

/** The backups the picked node can't read, such as those on a disk of this one. */
const backupsLeftBehind = (count: number, nodeName: string) => {
    const node = isolate(nodeName)

    return plural(count, {
        one: `# backup stays on ${node}. It can't be restored after the move, only deleted.`,
        other: `# backups stay on ${node}. They can't be restored after the move, only deleted.`,
    })
}

/**
 * Picks a destination node and says what it does to the server before anything
 * is committed.
 *
 * The disposition is the panel's answer, not the operator's: Convoy records
 * which pools a bridge fronts, so "the IP follows" is a question it can answer,
 * and new addresses are shown as the ones the server would get rather than as
 * a warning to interpret.
 */
const MigrateServerModal = ({ server }: Props) => {
    const { i18n } = useLingui()
    const [open, setOpen] = useState(false)
    const [picked, setPicked] = useState<string | null>(null)
    const [placement, setPlacement] = useState(NOWHERE)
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

    // The plan's row for the node. What the picked storage and network make of
    // it is the preview's to say.
    const row = plan?.candidates.find(row => candidateKey(row) === picked)
    // A member of the cluster can be listed twice, once per transport.
    const listedTwice = new Set(
        (plan?.candidates ?? [])
            .map(row => row.nodeId)
            .filter((id, index, ids) => ids.indexOf(id) !== index)
    )

    const {
        data: preview,
        isFetching: previewing,
        error: previewError,
    } = useMigrationPreview(
        open && row ? server.uuid : null,
        row?.nodeId ?? null,
        row?.transport ?? null,
        placement
    )
    const candidate = preview?.candidate ?? row
    const reallocates = candidate?.disposition === 'reallocate'
    const space = preview?.space
    const blocked =
        candidate?.blockedReason ??
        space?.refusal ??
        (preview?.isShortOnAddresses
            ? t`This network no longer has enough free addresses to replace the server’s.`
            : null)
    const storageId = preview?.storageId ?? placement.storageId
    const networkId = preview?.networkInterfaceId ?? placement.networkId

    const pick = (key: string | null) => {
        setPicked(key)
        setPlacement(NOWHERE)
    }

    // Every pick is a different set of addresses, so the acknowledgment it
    // covers is gone the moment one changes.
    useEffect(() => setAcknowledged(false), [picked, placement])

    const serverName = server.name
    const devices = plan?.localResources.join(', ')

    const ready =
        preview !== undefined &&
        !previewing &&
        !blocked &&
        (storageId !== null || preview.storages.length === 0) &&
        (!reallocates || acknowledged)

    const [state, submit] = useAsyncFunction(async () => {
        if (candidate === undefined) return

        try {
            await migrateServer(
                server.uuid,
                candidate,
                { storageId, networkId },
                acknowledged
            )

            await queryClient.invalidateQueries({
                queryKey: serverQueries.all(),
            })
            await queryClient.invalidateQueries({
                queryKey: migrationQueries.all(),
            })

            toast.add({ title: t`Migration started`, type: 'success' })
            setOpen(false)
            pick(null)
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
                if (!next) pick(null)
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
                    {isPending && <Skeleton className={'h-[68px] w-full'} />}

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

                    {space?.warning && <NoticeLine>{space.warning}</NoticeLine>}

                    {plan && row && row.backupsLeftBehind > 0 && (
                        <NoticeLine>
                            {backupsLeftBehind(
                                row.backupsLeftBehind,
                                plan.sourceNodeName
                            )}
                        </NoticeLine>
                    )}

                    {row &&
                        plan?.transportsEjectingMedia.includes(
                            row.transport
                        ) && (
                            <NoticeLine>
                                <Trans>
                                    The mounted ISO is ejected before the move.
                                    It stays in the library, so it can be
                                    mounted again afterward.
                                </Trans>
                            </NoticeLine>
                        )}

                    {plan && plan.candidates.length > 0 && (
                        <DestinationSelect
                            destinations={plan.candidates.map(option => ({
                                key: candidateKey(option),
                                name: option.nodeName,
                                qualifier: listedTwice.has(option.nodeId)
                                    ? i18n._(transportLabels[option.transport])
                                    : null,
                                keywords: option.nodeTags,
                                badge: (
                                    <VerdictBadge
                                        candidate={
                                            option === row && candidate
                                                ? candidate
                                                : option
                                        }
                                    />
                                ),
                                facts: facts(option, plan.isRunning),
                                refusal: option.blockedReason,
                            }))}
                            value={picked}
                            onPick={pick}
                        />
                    )}

                    {row && !preview && previewing && (
                        <>
                            <Skeleton className={'h-[60px] w-full'} />
                            <Skeleton className={'h-72 w-full'} />
                        </>
                    )}

                    {previewError && (
                        <Alert variant={'destructive'}>
                            <AlertDescription>
                                {getApiErrorMessage(
                                    previewError,
                                    t`Couldn’t check the move. Pick the node again.`
                                )}
                            </AlertDescription>
                        </Alert>
                    )}

                    {preview && (
                        <MoveFields
                            storages={preview.storages}
                            storageId={storageId}
                            onStorage={id =>
                                setPlacement({ storageId: id, networkId })
                            }
                            networks={preview.networks}
                            networkId={networkId}
                            onNetwork={id =>
                                setPlacement({ storageId, networkId: id })
                            }
                        />
                    )}

                    {preview && blocked && (
                        <Alert variant={'destructive'}>
                            <AlertDescription>{blocked}</AlertDescription>
                        </Alert>
                    )}

                    {plan && preview && !blocked && (
                        <WhatChanges
                            plan={plan}
                            preview={preview}
                            disk={server.disk}
                        />
                    )}

                    {reallocates && preview && !blocked && (
                        <Field orientation={'horizontal'}>
                            <Checkbox
                                id={acknowledgeId}
                                checked={acknowledged}
                                onCheckedChange={next =>
                                    setAcknowledged(Boolean(next))
                                }
                            />
                            <FieldLabel htmlFor={acknowledgeId}>
                                <Trans>Change this server’s addresses</Trans>
                            </FieldLabel>
                        </Field>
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
                        loading={state.loading}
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
