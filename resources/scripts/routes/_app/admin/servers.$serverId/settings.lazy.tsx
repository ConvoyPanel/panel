import OveragePenaltyFields from '@/features/bandwidth/components/OveragePenaltyFields.tsx'
import {
    BYTES_PER_MB,
    overagePenaltyDefaults,
    overagePenaltyPayload,
} from '@/features/bandwidth/overage-penalty.ts'
import {
    type ServerBuildUpdate,
    serverBuildSchema,
    serverQueries,
    updateServerBuild,
    useServer,
} from '@/features/servers/admin/api.ts'
import ServerGeneralCard from '@/features/servers/components/admin/detail/ServerGeneralCard.tsx'
import ServerHardwareCard from '@/features/servers/components/admin/detail/ServerHardwareCard.tsx'
import ServerNetworkFields from '@/features/servers/components/admin/detail/ServerNetworkFields.tsx'
import ServerNotices from '@/features/servers/components/admin/detail/ServerNotices.tsx'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Server } from '@/types/server.ts'
import { keepEdits, pickDirty } from '@/utils/forms.ts'
import {
    getApiErrorMessage,
    handleFormErrors,
    hasFieldErrorsOutside,
} from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { z } from 'zod'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, LimitField } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const GIBIBYTE = 1024 ** 3

/** Bytes as the GiB a field shows. Rounded, but only an edit is sent back. */
const inGib = (bytes: number) =>
    String(bytes === -1 ? -1 : Math.round((bytes / GIBIBYTE) * 1000) / 1000)

/** Proxmox takes megabytes a second, and connections are sold in Mbit/s. */
const SpeedInMbit = () => {
    const speed = Number(useWatch({ name: 'speedLimit' }))
    const mbit = Math.round(speed * 8 * 100) / 100

    return speed > 0 ? (
        <Trans>Caps every NIC at {mbit} Mbit/s.</Trans>
    ) : (
        <Trans>Caps every NIC.</Trans>
    )
}

const defaultsFromServer = (
    server: Server
): z.input<typeof serverBuildSchema> => ({
    cpu: String(server.cpu),
    memory: inGib(server.memory),
    disk: inGib(server.disk),
    backupCountLimit: String(server.backup.countLimit),
    backupSizeLimit: inGib(server.backup.sizeLimit),
    bandwidthLimit: inGib(server.bandwidth.limit),
    bandwidthUsage: inGib(server.bandwidth.usage),
    bandwidthResetDay: String(server.bandwidth.resetDay),
    networkInterfaceId:
        server.networkInterfaceId === null
            ? ''
            : String(server.networkInterfaceId),
    vlanTag: server.vlanTag === null ? '' : String(server.vlanTag),
    // A null column is uncapped, which the form holds as -1 (the speed
    // limit's switch is off) — the same sentinel the quota and backup limits
    // use.
    speedLimit:
        server.bandwidth.speedLimit == null
            ? '-1'
            : String(server.bandwidth.speedLimit / BYTES_PER_MB),
    ...overagePenaltyDefaults(server.bandwidth.overagePenalty),
})

const ServerBuildSettings = () => {
    const { t } = useLingui()
    const { serverId } = Route.useParams()
    const numericServerId = Number(serverId)
    const { data: server, isLoading } = useServer(numericServerId)
    const mutateServer = useQueryMutator<Server>(
        serverQueries.detail(numericServerId).queryKey
    )
    const mutateServerLists = useQueryMutator(serverQueries.lists())

    const form = useForm<z.input<typeof serverBuildSchema>>({
        resolver: zodResolver(serverBuildSchema),
    })

    const { isDirty, dirtyFields } = form.formState

    useEffect(() => {
        if (server) form.reset(defaultsFromServer(server), keepEdits)
    }, [form, server])

    const { mutateAsync: save } = useMutation({
        mutationFn: (payload: ServerBuildUpdate) =>
            updateServerBuild(numericServerId, payload),
    })

    const submit = async (payload: z.infer<typeof serverBuildSchema>) => {
        try {
            // Only the edits: the rest may have been changed in another tab,
            // and usage is counted all the time.
            const {
                networkInterfaceId,
                vlanTag,
                overagePenaltyMode,
                overagePenaltyAction,
                overagePenaltyRate,
                ...build
            } = pickDirty(payload, dirtyFields)
            const updatedServer = await save({
                ...build,
                network:
                    networkInterfaceId !== undefined || vlanTag !== undefined
                        ? {
                              networkInterfaceId: Number(
                                  payload.networkInterfaceId
                              ),
                              vlanTag:
                                  payload.vlanTag === ''
                                      ? null
                                      : Number(payload.vlanTag),
                          }
                        : undefined,
                overagePenalty:
                    overagePenaltyMode !== undefined ||
                    overagePenaltyAction !== undefined ||
                    overagePenaltyRate !== undefined
                        ? overagePenaltyPayload(payload)
                        : undefined,
            })
            await mutateServer(() => updatedServer, false)
            await mutateServerLists()
            form.reset(defaultsFromServer(updatedServer))
            toast.add({ title: t`Server limits updated`, type: 'success' })
        } catch (error) {
            const mapping = {
                'backup_count_limit': 'backupCountLimit',
                'backup_size_limit': 'backupSizeLimit',
                'bandwidth_limit': 'bandwidthLimit',
                'bandwidth_usage': 'bandwidthUsage',
                'bandwidth_reset_day': 'bandwidthResetDay',
                'speed_limit': 'speedLimit',
                'network_interface_id': 'networkInterfaceId',
                'vlan_tag': 'vlanTag',
                'overage_penalty': 'overagePenaltyMode',
                'overage_penalty.action': 'overagePenaltyAction',
                'overage_penalty.rate': 'overagePenaltyRate',
            }
            if (
                !handleFormErrors(error, form.setError, mapping) ||
                hasFieldErrorsOutside(error, [
                    'cpu',
                    'memory',
                    'disk',
                    ...Object.keys(mapping),
                ])
            ) {
                toast.add({
                    title: getApiErrorMessage(
                        error,
                        t`Couldn't update the server limits`
                    ),
                    type: 'error',
                })
            }
        }
    }

    if (isLoading || !server) {
        return (
            <>
                <Heading>
                    <Trans>Build & limits</Trans>
                </Heading>
                <Skeleton className={'h-96'} />
            </>
        )
    }

    const inheritedPenalty =
        server.node?.overagePenalty ??
        server.node?.defaultOveragePenalty ??
        null

    return (
        <div className={'@container space-y-4'}>
            <Heading>
                <Trans>Build & limits</Trans>
            </Heading>
            <ServerNotices serverId={server.id} />

            <ServerGeneralCard server={server} />

            <ServerHardwareCard server={server} />

            <Form {...form}>
                <form noValidate onSubmit={form.handleSubmit(submit as any)}>
                    <div className={'grid grid-cols-1 gap-4 @xl:grid-cols-2'}>
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Resources</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent className={'space-y-4'}>
                                <InputForm
                                    name={'cpu'}
                                    label={'vCPU'}
                                    type={'number'}
                                    min={1}
                                />
                                <div
                                    className={
                                        'grid grid-cols-1 gap-4 @md:grid-cols-2'
                                    }
                                >
                                    <InputForm
                                        name={'memory'}
                                        label={t`Memory`}
                                        type={'number'}
                                        min={0}
                                        step={'any'}
                                        suffix={'GiB'}
                                    />
                                    <InputForm
                                        name={'disk'}
                                        label={t`Primary disk`}
                                        type={'number'}
                                        min={0}
                                        step={'any'}
                                        suffix={'GiB'}
                                    />
                                </div>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Backups</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <LimitField
                                    name={'backupCountLimit'}
                                    label={t`Backups`}
                                    offLabel={t`Unlimited`}
                                    min={0}
                                />
                                <LimitField
                                    name={'backupSizeLimit'}
                                    label={t`Backup storage`}
                                    suffix={'GiB'}
                                    offLabel={t`Unlimited`}
                                    min={0}
                                    step={'any'}
                                />
                            </CardContent>
                        </Card>

                        <ServerNetworkFields server={server} />

                        <Card className={'@xl:col-span-2'}>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Bandwidth</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <LimitField
                                    name={'bandwidthLimit'}
                                    label={t`Monthly quota`}
                                    suffix={'GiB'}
                                    offLabel={t`Unmetered`}
                                    min={0}
                                    step={'any'}
                                />
                                <LimitField
                                    name={'speedLimit'}
                                    label={t`Speed limit`}
                                    description={<SpeedInMbit />}
                                    suffix={'MB/s'}
                                    offLabel={t`Uncapped`}
                                    min={1}
                                    step={'any'}
                                />
                                <div className={'space-y-4 border-t p-4'}>
                                    <div
                                        className={
                                            'grid grid-cols-1 gap-4 @md:grid-cols-2'
                                        }
                                    >
                                        <InputForm
                                            name={'bandwidthUsage'}
                                            label={t`Current usage`}
                                            type={'number'}
                                            min={0}
                                            step={'any'}
                                            suffix={'GiB'}
                                        />
                                        <InputForm
                                            name={'bandwidthResetDay'}
                                            label={t`Resets on day`}
                                            type={'number'}
                                            min={1}
                                            max={31}
                                            description={t`Of each month. 29 to 31 reset on the last day of a shorter month.`}
                                        />
                                    </div>
                                    <OveragePenaltyFields
                                        inheritedFrom={inheritedPenalty}
                                        inheritedLabel={'node'}
                                    />
                                </div>
                            </CardContent>
                        </Card>
                    </div>

                    <div className={'mt-4 flex justify-end'}>
                        <FormButton className={'flex'} disabled={!isDirty}>
                            <Trans>Save changes</Trans>
                        </FormButton>
                    </div>
                </form>
            </Form>
        </div>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/servers/$serverId/settings'
)({
    component: ServerBuildSettings,
})
