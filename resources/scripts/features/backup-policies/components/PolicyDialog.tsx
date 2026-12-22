import {
    AdvancedFields,
    CadenceFields,
} from '@/features/backup-schedules/components/CadenceFields.tsx'
import {
    cadenceDefaults,
    cadenceToForm,
} from '@/features/backup-schedules/schema.ts'
import { useNodeTags, useNodes } from '@/features/nodes/api.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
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
import { CheckboxForm, InputForm, TagsForm } from '@/components/ui/Forms'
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

export type PolicyDialogTarget =
    /** From a node's page, the new policy starts with that node's tags. */
    | { mode: 'new'; nodeTags?: string[] }
    | { mode: 'edit'; policy: BackupPolicy }

const blank = (nodeTags?: string[]): PolicyForm => ({
    name: '',
    appliesToAllNodes: nodeTags === undefined,
    nodeTags: nodeTags ?? [],
    ...cadenceDefaults,
    clientsCanChange: false,
    clientsCanDisable: false,
    mode: 'snapshot',
    compressionType: 'zstd',
})

const toForm = (policy: BackupPolicy): PolicyForm => ({
    name: policy.name,
    appliesToAllNodes: policy.appliesToAllNodes,
    nodeTags: policy.nodeTags,
    ...cadenceToForm(policy),
    clientsCanChange: policy.clientsCanChange,
    clientsCanDisable: policy.clientsCanDisable,
    mode: policy.mode,
    compressionType: policy.compressionType,
})

/** How many nodes carry every tag, from the node list. */
const describeMatches = (count: number, tags: number) => {
    if (tags === 1) {
        return count === 0
            ? t`No node has this tag`
            : plural(count, {
                  one: '# node has this tag',
                  other: '# nodes have this tag',
              })
    }

    return count === 0
        ? t`No node has all of these tags`
        : plural(count, {
              one: '# node has all of these tags',
              other: '# nodes have all of these tags',
          })
}

const TagsField = () => {
    const tags = useWatch({ name: 'nodeTags' }) as string[]
    const { data: suggestions } = useNodeTags()
    const { data: nodes } = useNodes({ perPage: 100 })

    const count = nodes?.items.filter(node =>
        tags.every(tag => node.tags.includes(tag))
    ).length

    return (
        <div className='-mt-2'>
            <TagsForm
                name='nodeTags'
                placeholder='fra, nvme'
                suggestions={suggestions}
                description={
                    tags.length > 0 && count !== undefined
                        ? describeMatches(count, tags.length)
                        : undefined
                }
            />
        </div>
    )
}

const AppliesTo = () => {
    const allNodes = useWatch({ name: 'appliesToAllNodes' }) as boolean

    return (
        <>
            <FormField
                name='appliesToAllNodes'
                render={({ field }) => (
                    <FormItem>
                        <FormLabel>
                            <Trans>Applies to</Trans>
                        </FormLabel>
                        <FormControl>
                            <SegmentedControl
                                size='lg'
                                value={field.value ? 'all' : 'tagged'}
                                onValueChange={value =>
                                    field.onChange(value === 'all')
                                }
                                aria-label={t`Applies to`}
                                className='flex w-full'
                            >
                                <SegmentedControlItem
                                    value='all'
                                    className='flex-1'
                                >
                                    <Trans>All nodes</Trans>
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value='tagged'
                                    className='flex-1'
                                >
                                    <Trans>Tagged nodes</Trans>
                                </SegmentedControlItem>
                            </SegmentedControl>
                        </FormControl>
                    </FormItem>
                )}
            />
            {!allNodes && <TagsField />}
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
                : blank(target.nodeTags)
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
                title: policy ? t`Policy saved` : t`Policy created`,
                type: 'success',
            })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title:
                        e instanceof AxiosError && e.response?.data?.message
                            ? e.response.data.message
                            : policy
                              ? t`Couldn’t save the policy.`
                              : t`Couldn’t create the policy.`,
                    type: 'error',
                })
            }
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
                        {policy ? t`Edit policy` : t`New policy`}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className='space-y-4'>
                            <InputForm
                                name='name'
                                label={t`Name`}
                                autoComplete='off'
                                data-1p-ignore
                                data-lpignore='true'
                                data-bwignore
                                data-form-type='other'
                            />
                            <AppliesTo />
                            <CadenceFields />
                            <div className='flex flex-col gap-1.5'>
                                <span className='text-hint text-foreground font-medium'>
                                    <Trans>Clients can</Trans>
                                </span>
                                <div className='grid grid-cols-1 gap-2 sm:grid-cols-2 sm:gap-4'>
                                    <CheckboxForm
                                        name='clientsCanChange'
                                        label={t`Change the schedule`}
                                    />
                                    <CheckboxForm
                                        name='clientsCanDisable'
                                        label={t`Turn it off`}
                                    />
                                </div>
                            </div>
                            <AdvancedFields />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className='mt-4'>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant='ghost' type='button'>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                {policy ? t`Save` : t`Create policy`}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default PolicyDialog
