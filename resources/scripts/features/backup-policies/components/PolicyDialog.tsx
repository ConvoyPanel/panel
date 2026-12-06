import {
    AdvancedFields,
    CadenceFields,
} from '@/features/backup-schedules/components/CadenceFields.tsx'
import {
    cadenceDefaults,
    cadenceToForm,
} from '@/features/backup-schedules/schema.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { AxiosError } from 'axios'
import { useEffect, useRef } from 'react'
import { type Resolver, useForm, useWatch } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Form,
    FormButton,
    FormControl,
    FormField,
    FormItem,
    FormLabel,
} from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

import {
    type BackupPolicy,
    type PolicyForm,
    createPolicy,
    policySchema,
    refreshPolicies,
    updatePolicy,
} from '../api.ts'
import NodesField from './NodesField.tsx'

export type PolicyDialogTarget =
    /** From a node's page, the new policy starts on that node. */
    { mode: 'new'; nodeId?: number } | { mode: 'edit'; policy: BackupPolicy }

const blank = (nodeId?: number): PolicyForm => ({
    name: '',
    appliesToAllNodes: nodeId === undefined,
    nodeIds: nodeId === undefined ? [] : [nodeId],
    ...cadenceDefaults,
    clientsCanChange: false,
    clientsCanDisable: false,
    mode: 'snapshot',
    compressionType: 'zstd',
})

const toForm = (policy: BackupPolicy): PolicyForm => ({
    name: policy.name,
    appliesToAllNodes: policy.appliesToAllNodes,
    nodeIds: policy.nodes.map(node => node.id),
    ...cadenceToForm(policy),
    clientsCanChange: policy.clientsCanChange,
    clientsCanDisable: policy.clientsCanDisable,
    mode: policy.mode,
    compressionType: policy.compressionType,
})

const AppliesTo = ({ known }: { known?: BackupPolicy['nodes'] }) => {
    const allNodes = useWatch({ name: 'appliesToAllNodes' }) as boolean

    return (
        <>
            <FormField
                name='appliesToAllNodes'
                render={({ field }) => (
                    <FormItem>
                        <FormLabel>Applies to</FormLabel>
                        <FormControl>
                            <SegmentedControl
                                size='lg'
                                value={field.value ? 'all' : 'selected'}
                                onValueChange={value =>
                                    field.onChange(value === 'all')
                                }
                                aria-label='Applies to'
                                className='flex w-full'
                            >
                                <SegmentedControlItem
                                    value='all'
                                    className='flex-1'
                                >
                                    All nodes
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value='selected'
                                    className='flex-1'
                                >
                                    Selected nodes
                                </SegmentedControlItem>
                            </SegmentedControl>
                        </FormControl>
                    </FormItem>
                )}
            />
            {!allNodes && <NodesField known={known} />}
        </>
    )
}

interface Props {
    target: PolicyDialogTarget | null
    close: () => void
}

/** New policy and editing one (New policy board). */
const PolicyDialog = ({ target, close }: Props) => {
    // Kept past close, so the title doesn't change while it fades out.
    const shown = useRef(target)
    if (target) shown.current = target
    const policy =
        shown.current?.mode === 'edit' ? shown.current.policy : undefined

    const form = useForm<PolicyForm>({
        resolver: zodResolver(policySchema) as unknown as Resolver<PolicyForm>,
        defaultValues: blank(),
    })

    useEffect(() => {
        if (!target) return

        form.reset(
            target.mode === 'edit'
                ? toForm(target.policy)
                : blank(target.nodeId)
        )
    }, [target, form])

    const submit = async (values: PolicyForm) => {
        try {
            if (policy) {
                await updatePolicy(policy.uuid, values)
            } else {
                await createPolicy(values)
            }

            await refreshPolicies()
            close()
            toast.add({
                title: policy ? 'Policy saved' : 'Policy created',
                type: 'success',
            })
        } catch (e) {
            handleFormErrors(e, form.setError)
            toast.add({
                title:
                    e instanceof AxiosError && e.response?.data?.message
                        ? e.response.data.message
                        : policy
                          ? 'Couldn’t save the policy.'
                          : 'Couldn’t create the policy.',
                type: 'error',
            })
        }
    }

    return (
        <ResponsiveDialog
            open={target !== null}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {policy ? 'Edit policy' : 'New policy'}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className='space-y-4'>
                            <InputForm
                                name='name'
                                label='Name'
                                autoComplete='off'
                                data-1p-ignore
                                data-lpignore='true'
                                data-bwignore
                                data-form-type='other'
                            />
                            <AppliesTo known={policy?.nodes} />
                            <CadenceFields />
                            <div className='flex flex-col gap-1.5'>
                                <span className='text-hint text-foreground font-medium'>
                                    Clients can
                                </span>
                                <div className='grid grid-cols-1 gap-2 sm:grid-cols-2 sm:gap-4'>
                                    <CheckboxForm
                                        name='clientsCanChange'
                                        label='Change the schedule'
                                    />
                                    <CheckboxForm
                                        name='clientsCanDisable'
                                        label='Turn it off'
                                    />
                                </div>
                            </div>
                            <AdvancedFields />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className='mt-4'>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant='ghost' type='button'>
                                        Cancel
                                    </Button>
                                }
                            />
                            <FormButton>
                                {policy ? 'Save' : 'Create policy'}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default PolicyDialog
