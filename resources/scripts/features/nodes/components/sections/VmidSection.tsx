import {
    type NodeVmids,
    useNodeVmids,
    useUpdateNodeVmids,
    vmidRangeSchema,
} from '@/features/nodes/vmids.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const rangeLabel = ({ rangeStart, rangeEnd }: NodeVmids) => {
    if (rangeStart === null && rangeEnd === null) return 'Any'
    if (rangeEnd === null) return `From ${rangeStart}`
    if (rangeStart === null) return `Up to ${rangeEnd}`
    return `${rangeStart}–${rangeEnd}`
}

const RangeDialog = ({
    nodeId,
    vmids,
    onClose,
}: {
    nodeId: number
    vmids: NodeVmids
    onClose: () => void
}) => {
    const update = useUpdateNodeVmids(nodeId)

    const form = useForm<z.input<typeof vmidRangeSchema>>({
        resolver: zodResolver(vmidRangeSchema),
        defaultValues: {
            rangeStart:
                vmids.rangeStart === null ? '' : String(vmids.rangeStart),
            rangeEnd: vmids.rangeEnd === null ? '' : String(vmids.rangeEnd),
        },
    })

    const submit = async (values: z.infer<typeof vmidRangeSchema>) => {
        try {
            await update.mutateAsync(values)
            toast.add({ title: 'VMID range saved', type: 'success' })
            onClose()
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({ title: 'Couldn’t save the range.', type: 'error' })
            }
        }
    }

    return (
        <ResponsiveDialogContent>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>VMID range</ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    {vmids.scope === 'cluster'
                        ? `New servers on every node in ${vmids.clusterName ?? 'this cluster'} get a VMID in this range.`
                        : 'New servers on this node get a VMID in this range.'}{' '}
                    Leave a field empty to leave that end open. A new range
                    starts from its lowest free VMID.
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>
            <Form {...form}>
                {/* The dialog renders in a portal, but React still bubbles its
                    submit to the settings form around this card. */}
                <form
                    onSubmit={e => {
                        e.stopPropagation()
                        void form.handleSubmit(submit as never)(e)
                    }}
                >
                    <ResponsiveDialogBody>
                        <div className={'grid grid-cols-2 gap-3'}>
                            <InputForm
                                name={'rangeStart'}
                                label={'From'}
                                inputMode={'numeric'}
                                placeholder={'100'}
                            />
                            <InputForm
                                name={'rangeEnd'}
                                label={'To'}
                                inputMode={'numeric'}
                                placeholder={'999999999'}
                            />
                        </div>
                    </ResponsiveDialogBody>
                    <ResponsiveDialogFooter className={'mt-4'}>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    Cancel
                                </Button>
                            }
                        />
                        <FormButton>Save</FormButton>
                    </ResponsiveDialogFooter>
                </form>
            </Form>
        </ResponsiveDialogContent>
    )
}

/**
 * Where the node's new servers get their VMIDs: the range, and the VMID the
 * panel tries next. On a clustered node both belong to the whole cluster.
 */
const VmidSection = ({ nodeId }: { nodeId: number }) => {
    const { data: vmids } = useNodeVmids(nodeId)
    const [isEditing, setIsEditing] = useState(false)

    return (
        <Card>
            <CardHeader>
                <CardTitle>VMIDs</CardTitle>
                <CardAction>
                    <Button
                        type={'button'}
                        variant={'outline'}
                        size={'sm'}
                        disabled={!vmids}
                        onClick={() => setIsEditing(true)}
                    >
                        Edit range
                    </Button>
                </CardAction>
            </CardHeader>
            <CardContent variant={'rows'} as={'dl'}>
                {vmids ? (
                    <>
                        <CardDetail label={'Range'}>
                            {rangeLabel(vmids)}
                        </CardDetail>
                        <CardDetail label={'Next'}>
                            {vmids.nextVmid ?? 'Lowest free'}
                        </CardDetail>
                        {vmids.scope === 'cluster' && (
                            <CardDetail label={'Shared by'}>
                                {`Every node in ${vmids.clusterName ?? 'the cluster'}`}
                            </CardDetail>
                        )}
                    </>
                ) : (
                    <Skeleton className={'m-4 h-4 w-32'} />
                )}
            </CardContent>

            <ResponsiveDialog
                open={isEditing}
                onOpenChange={open => setIsEditing(open)}
            >
                {vmids && isEditing && (
                    <RangeDialog
                        nodeId={nodeId}
                        vmids={vmids}
                        onClose={() => setIsEditing(false)}
                    />
                )}
            </ResponsiveDialog>
        </Card>
    )
}

export default VmidSection
