import Can from '@/features/auth/components/Can.tsx'
import {
    type NodeVmids,
    useNodeVmids,
    useUpdateNodeVmids,
    vmidRangeSchema,
} from '@/features/nodes/vmids.ts'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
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
    if (rangeStart === null) {
        return rangeEnd === null ? t`Any` : t`Up to ${rangeEnd}`
    }
    if (rangeEnd === null) return t`From ${rangeStart}`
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
    const { clusterName } = vmids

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
            toast.add({ title: t`VMID range saved`, type: 'success' })
            onClose()
        } catch (e) {
            setFormError(form, e, t`Couldn’t save the range.`)
        }
    }

    return (
        <ResponsiveDialogContent>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>
                    <Trans>VMID range</Trans>
                </ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    {vmids.scope !== 'cluster'
                        ? t`New servers on this node get a VMID in this range.`
                        : clusterName
                          ? t`New servers on every node in ${clusterName} get a VMID in this range.`
                          : t`New servers on every node in this cluster get a VMID in this range.`}{' '}
                    <Trans>
                        Leave a field empty to leave that end open. A new range
                        starts from its lowest free VMID.
                    </Trans>
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>
            <Form {...form}>
                {/* The dialog renders in a portal, but React still bubbles its
                    submit to the settings form around this card. */}
                <form
                    noValidate
                    onSubmit={e => {
                        e.stopPropagation()
                        void form.handleSubmit(submit as never)(e)
                    }}
                >
                    <ResponsiveDialogBody>
                        <div className={'grid grid-cols-2 gap-3'}>
                            <InputForm
                                name={'rangeStart'}
                                label={t`From`}
                                inputMode={'numeric'}
                                placeholder={'100'}
                            />
                            <InputForm
                                name={'rangeEnd'}
                                label={t`To`}
                                inputMode={'numeric'}
                                placeholder={'999999999'}
                            />
                        </div>
                    </ResponsiveDialogBody>
                    <ResponsiveDialogFooter className={'mt-4'}>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <FormButton>
                            <Trans>Save</Trans>
                        </FormButton>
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
    const clusterName = vmids?.clusterName
    const [isEditing, setIsEditing] = useState(false)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>VMIDs</Trans>
                </CardTitle>
                <Can permission='nodes.manage'>
                    <CardAction>
                        <Button
                            type={'button'}
                            variant={'outline'}
                            size={'sm'}
                            disabled={!vmids}
                            onClick={() => setIsEditing(true)}
                        >
                            <Trans>Edit range</Trans>
                        </Button>
                    </CardAction>
                </Can>
            </CardHeader>
            <CardContent variant={'rows'} as={'dl'}>
                {vmids ? (
                    <>
                        <CardDetail label={t`Range`}>
                            {rangeLabel(vmids)}
                        </CardDetail>
                        <CardDetail
                            label={t({
                                message: 'Next',
                                context: 'next free VMID',
                            })}
                        >
                            {vmids.nextVmid ?? t`Lowest free`}
                        </CardDetail>
                        {vmids.scope === 'cluster' && (
                            <CardDetail label={t`Shared by`}>
                                {clusterName
                                    ? t`Every node in ${clusterName}`
                                    : t`Every node in the cluster`}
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
