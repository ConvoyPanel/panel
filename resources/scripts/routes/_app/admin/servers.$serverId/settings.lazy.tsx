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
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Server } from '@/types/server.ts'
import { keepEdits, pickDirty } from '@/utils/forms.ts'
import {
    getApiErrorMessage,
    handleFormErrors,
    hasFieldErrorsOutside,
} from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { IconCheck } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, LimitField } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const MEBIBYTE = 1024 * 1024

const defaultsFromServer = (
    server: Server
): z.input<typeof serverBuildSchema> => ({
    cpu: String(server.cpu),
    memory: String(server.memory / MEBIBYTE),
    disk: String(server.disk / MEBIBYTE),
    backupCountLimit: String(server.backup.countLimit),
    backupSizeLimit: String(
        server.backup.sizeLimit === -1 ? -1 : server.backup.sizeLimit / MEBIBYTE
    ),
    bandwidthLimit: String(
        server.bandwidth.limit === -1 ? -1 : server.bandwidth.limit / MEBIBYTE
    ),
    // Usage is a running count of bytes, so rarely a whole MiB. Two decimals
    // are enough to read it by, and it's only sent back when edited.
    bandwidthUsage: String(
        Math.round((server.bandwidth.usage / MEBIBYTE) * 100) / 100
    ),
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
            toast.add({ title: 'Server limits updated', type: 'success' })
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
                        "Couldn't update the server limits"
                    ),
                    type: 'error',
                })
            }
        }
    }

    if (isLoading || !server) {
        return (
            <>
                <Heading>Build & limits</Heading>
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
            <Heading>Build & limits</Heading>

            <ServerGeneralCard server={server} />

            <ServerHardwareCard server={server} />

            <Form {...form}>
                <form onSubmit={form.handleSubmit(submit as any)}>
                    <div className={'grid grid-cols-1 gap-4 @xl:grid-cols-2'}>
                        <Card>
                            <CardHeader>
                                <CardTitle>Resources</CardTitle>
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
                                        label={'Memory'}
                                        type={'number'}
                                        min={16}
                                        suffix={'MiB'}
                                    />
                                    <InputForm
                                        name={'disk'}
                                        label={'Primary disk'}
                                        type={'number'}
                                        min={1}
                                        suffix={'MiB'}
                                    />
                                </div>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>Backups</CardTitle>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <LimitField
                                    name={'backupCountLimit'}
                                    label={'Backups'}
                                    offLabel={'Unlimited'}
                                    min={0}
                                />
                                <LimitField
                                    name={'backupSizeLimit'}
                                    label={'Backup storage'}
                                    suffix={'MiB'}
                                    offLabel={'Unlimited'}
                                    min={0}
                                    step={'any'}
                                />
                            </CardContent>
                        </Card>

                        <ServerNetworkFields server={server} />

                        <Card className={'@xl:col-span-2'}>
                            <CardHeader>
                                <CardTitle>Bandwidth</CardTitle>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <LimitField
                                    name={'bandwidthLimit'}
                                    label={'Monthly quota'}
                                    suffix={'MiB'}
                                    offLabel={'Unmetered'}
                                    min={0}
                                    step={'any'}
                                />
                                <LimitField
                                    name={'speedLimit'}
                                    label={'Speed limit'}
                                    description={'Caps every NIC.'}
                                    suffix={'MB/s'}
                                    offLabel={'Uncapped'}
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
                                            label={'Current usage'}
                                            type={'number'}
                                            min={0}
                                            step={'any'}
                                            suffix={'MiB'}
                                        />
                                        <InputForm
                                            name={'bandwidthResetDay'}
                                            label={'Resets on day'}
                                            type={'number'}
                                            min={1}
                                            max={31}
                                            description={
                                                'Of each month. 29 to 31 reset on the last day of a shorter month.'
                                            }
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
                            Save changes <IconCheck className={'size-4'} />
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
