import {
    CPU_TYPES,
    type ServerHardware,
    serverHardwareQuery,
    updateServerHardware,
    useServerHardware,
} from '@/features/servers/admin/hardware.ts'
import { isUsable } from '@/features/servers/lifecycle.ts'
import { Server } from '@/types/server.ts'
import { keepEdits, pickDirty } from '@/utils/forms.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { useEffect } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import {
    Form,
    FormButton,
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import { SwitchRow } from '@/components/ui/Forms'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const schema = z.object({
    cpuType: z.string().min(1),
    startOnBoot: z.boolean(),
    qemuAgent: z.boolean(),
})

type Values = z.infer<typeof schema>

const valuesOf = (hardware: ServerHardware): Values => ({
    cpuType: hardware.cpuType,
    startOnBoot: hardware.startOnBoot,
    qemuAgent: hardware.qemuAgent,
})

/**
 * The guest's CPU type, start on boot and guest agent, read from Proxmox. A
 * rebuild keeps what is set here.
 */
const ServerHardwareCard = ({ server }: { server: Server }) => {
    // The routes behind this need a built guest (RequireReadyServer).
    const isBuilt = isUsable(server.lifecycle)
    const { data, isLoading, isError } = useServerHardware(server.uuid, isBuilt)

    const form = useForm<Values>({ resolver: zodResolver(schema) })
    const cpuType = useWatch({ control: form.control, name: 'cpuType' })

    const { isDirty, dirtyFields } = form.formState

    useEffect(() => {
        if (data) form.reset(valuesOf(data), keepEdits)
    }, [form, data])

    const submit = async (values: Values) => {
        try {
            const saved = await updateServerHardware(
                server.uuid,
                pickDirty(values, dirtyFields)
            )
            queryClient.setQueryData(
                serverHardwareQuery(server.uuid).queryKey,
                saved
            )
            form.reset(valuesOf(saved))
            toast.add({
                title: 'Hardware settings saved',
                description: saved.hasPendingChanges
                    ? 'The CPU type and guest agent change the next time the server starts from off.'
                    : undefined,
                type: 'success',
            })
        } catch (error) {
            if (
                !handleFormErrors(error, form.setError, {
                    cpu_type: 'cpuType',
                    start_on_boot: 'startOnBoot',
                    qemu_agent: 'qemuAgent',
                })
            ) {
                toast.add({
                    title: "Couldn't save the hardware settings",
                    type: 'error',
                })
            }
        }
    }

    // A model typed in through the API, which the list doesn't name.
    const items = [
        ...CPU_TYPES,
        ...(cpuType && !CPU_TYPES.some(type => type.value === cpuType)
            ? [{ value: cpuType, label: cpuType, hint: '' }]
            : []),
    ]
    const hint = items.find(item => item.value === cpuType)?.hint

    return (
        <Card>
            <CardHeader>
                <CardTitle>Hardware</CardTitle>
            </CardHeader>
            {!isBuilt ? (
                <CardContent className={'text-muted-foreground'}>
                    Available once the server is built.
                </CardContent>
            ) : isError ? (
                <CardContent className={'text-muted-foreground'}>
                    Couldn’t read the server’s settings from its node.
                </CardContent>
            ) : isLoading || !data ? (
                <CardContent>
                    <Skeleton className={'h-32'} />
                </CardContent>
            ) : (
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <CardContent className={'space-y-4'}>
                            <FormField
                                control={form.control}
                                name={'cpuType'}
                                render={({ field }) => (
                                    <FormItem>
                                        <FormLabel>CPU type</FormLabel>
                                        <Select
                                            items={items}
                                            value={field.value ?? null}
                                            onValueChange={field.onChange}
                                        >
                                            <FormControl>
                                                <SelectTrigger
                                                    className={'w-full'}
                                                >
                                                    <SelectValue />
                                                </SelectTrigger>
                                            </FormControl>
                                            <SelectContent>
                                                {items.map(item => (
                                                    <SelectItem
                                                        key={item.value}
                                                        value={item.value}
                                                    >
                                                        {item.label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        {hint && (
                                            <FormDescription>
                                                {hint}
                                            </FormDescription>
                                        )}
                                        <FormMessage />
                                    </FormItem>
                                )}
                            />
                        </CardContent>
                        <CardContent variant={'flush'}>
                            <SwitchRow
                                name={'startOnBoot'}
                                label={'Start on boot'}
                                description={
                                    'Proxmox starts the server when the node boots.'
                                }
                            />
                            <SwitchRow
                                name={'qemuAgent'}
                                label={'QEMU guest agent'}
                                description={
                                    'Lets the panel read the guest’s addresses and shut it down cleanly. The guest has to run the agent.'
                                }
                            />
                        </CardContent>
                        <CardContent
                            className={
                                'text-muted-foreground flex items-center justify-between gap-4 text-sm'
                            }
                        >
                            <span>
                                {data.hasPendingChanges
                                    ? 'Changes wait for the server to start from off.'
                                    : 'CPU type and agent changes take effect when the server next starts from off.'}
                            </span>
                            <FormButton disabled={!isDirty}>Save</FormButton>
                        </CardContent>
                    </form>
                </Form>
            )}
        </Card>
    )
}

export default ServerHardwareCard
