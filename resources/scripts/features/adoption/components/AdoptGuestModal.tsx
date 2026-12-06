import {
    type AdoptableGuest,
    type AdoptionAddress,
    VERDICT_LABELS,
    adoptGuest,
    adoptionQueries,
    claimsAddress,
    useAdoptionPreview,
} from '@/features/adoption/api.ts'
import { serverQueries } from '@/features/servers/admin/api.ts'
import UserPicker from '@/features/servers/components/admin/Create/pickers/UserPicker.tsx'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import byteSize from 'byte-size'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { CardContent, CardDetail, CardRow } from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const schema = z.object({
    userId: z.string({ error: 'An owner is required.' }).min(1),
    name: z.string().max(40).optional(),
})

interface Props {
    guest: AdoptableGuest | null
    onClose: () => void
}

const formatBytes = (bytes: number) => {
    const size = byteSize(bytes, { units: 'iec', precision: 2 })

    return `${size.value} ${size.unit}`
}

/**
 * One address the guest carries, with what adopting does to it: a green
 * pill when the server ends up holding it, amber when it is left unclaimed.
 */
const AddressRow = ({ address }: { address: AdoptionAddress }) => (
    <CardRow className={'flex-col items-stretch justify-center gap-0.5'}>
        <span className={'flex items-center justify-between gap-3'}>
            <span className={'font-medium tabular-nums'}>
                {address.ip}/{address.prefixLength}
            </span>
            <Badge
                variant={claimsAddress(address.verdict) ? 'success' : 'warning'}
            >
                {VERDICT_LABELS[address.verdict]}
            </Badge>
        </span>
        <span className={'text-hint text-muted-foreground'}>
            {address.reason}
        </span>
    </CardRow>
)

/**
 * Adopts one observed guest, showing everything the panel read off it first.
 *
 * Nothing here writes to the guest. What it can claim it claims; what it cannot
 * it names, and the server is created anyway with those addresses unclaimed and
 * a flag saying so, because refusing a whole guest over one ambiguous address
 * is how an import feature stops being used.
 */
const AdoptGuestModal = ({ guest, onClose }: Props) => {
    const { data: preview, isPending } = useAdoptionPreview(
        guest?.nodeId ?? null,
        guest?.vmid ?? null
    )

    const form = useForm<z.input<typeof schema>>({
        resolver: zodResolver(schema),
        defaultValues: { userId: '', name: '' },
    })

    useEffect(() => {
        form.reset({ userId: '', name: guest?.name ?? '' })
    }, [guest?.nodeId, guest?.vmid])

    const submit = async (data: z.input<typeof schema>) => {
        if (!guest) return

        try {
            await adoptGuest(guest.nodeId, guest.vmid, {
                userId: Number(data.userId),
                name: data.name,
            })

            await queryClient.invalidateQueries({
                queryKey: adoptionQueries.all(),
            })
            await queryClient.invalidateQueries({
                queryKey: serverQueries.all(),
            })

            toast.add({ title: 'Guest adopted', type: 'success' })
            onClose()
        } catch (e) {
            handleFormErrors(e, form.setError, { user_id: 'userId' })
            toast.add({
                title: 'Couldn’t adopt this guest.',
                description: e instanceof Error ? e.message : undefined,
                type: 'error',
            })
            throw e
        }
    }

    const unclaimed = (preview?.addresses ?? []).filter(
        address => !claimsAddress(address.verdict)
    )

    return (
        <ResponsiveDialog
            open={guest !== null}
            onOpenChange={open => !open && onClose()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Adopt {guest?.name ?? `VMID ${guest?.vmid}`}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className={'space-y-4'}>
                            {isPending && (
                                <Skeleton className={'h-32 w-full'} />
                            )}

                            {preview?.blockedReason && (
                                <Alert variant={'destructive'}>
                                    <AlertDescription>
                                        {preview.blockedReason}
                                    </AlertDescription>
                                </Alert>
                            )}

                            {preview && (
                                <CardContent
                                    variant={'rows'}
                                    as={'dl'}
                                    className={'flex-none'}
                                >
                                    <CardDetail label={'Node'}>
                                        {preview.nodeName}
                                    </CardDetail>
                                    <CardDetail label={'VMID'}>
                                        {preview.vmid}
                                    </CardDetail>
                                    <CardDetail label={'Resources'}>
                                        {preview.cpuCount} vCPU ·{' '}
                                        {formatBytes(preview.memory)} ·{' '}
                                        {formatBytes(preview.diskSize)}
                                    </CardDetail>
                                    {preview.bridge && (
                                        <CardDetail label={'Bridge'}>
                                            {preview.bridge}
                                        </CardDetail>
                                    )}
                                    {preview.storageName && (
                                        <CardDetail label={'Storage'}>
                                            {preview.storageName}
                                        </CardDetail>
                                    )}
                                    {preview.ignoredInterfaces.length > 0 && (
                                        <CardDetail label={'Left alone'}>
                                            {preview.ignoredInterfaces.join(
                                                ', '
                                            )}
                                        </CardDetail>
                                    )}
                                </CardContent>
                            )}

                            {preview && preview.addresses.length > 0 && (
                                <CardContent
                                    variant={'rows'}
                                    className={'flex-none'}
                                >
                                    {preview.addresses.map(address => (
                                        <AddressRow
                                            key={address.ip}
                                            address={address}
                                        />
                                    ))}
                                </CardContent>
                            )}

                            {preview?.hasUnmanagedIpConfig && (
                                <Alert variant={'info'}>
                                    <AlertDescription>
                                        Adopted with no addresses. Its address
                                        isn’t set by Convoy.
                                    </AlertDescription>
                                </Alert>
                            )}

                            {unclaimed.length > 0 && (
                                <Alert variant={'warning'}>
                                    <AlertDescription>
                                        The server is flagged until{' '}
                                        {unclaimed.length === 1
                                            ? 'this address is'
                                            : `these ${unclaimed.length} addresses are`}{' '}
                                        resolved.
                                    </AlertDescription>
                                </Alert>
                            )}

                            <UserPicker />
                            <InputForm name={'name'} label={'Name'} />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        Cancel
                                    </Button>
                                }
                            />
                            <FormButton
                                disabled={
                                    isPending || preview?.blockedReason != null
                                }
                            >
                                Adopt
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default AdoptGuestModal
