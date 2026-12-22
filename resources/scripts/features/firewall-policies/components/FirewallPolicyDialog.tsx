import { useNodeTags, useNodes } from '@/features/nodes/api.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { plural } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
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
import {
    CheckboxForm,
    InputForm,
    TagsForm,
    TextareaForm,
} from '@/components/ui/Forms'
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
    type FirewallPolicy,
    type FirewallPolicyForm,
    blankRule,
    createFirewallPolicy,
    firewallPolicySchema,
    refreshFirewallPolicies,
    ruleToForm,
    updateFirewallPolicy,
} from '../api.ts'
import ExemptServersField from './ExemptServersField.tsx'
import PolicyRulesField from './PolicyRulesField.tsx'

export type FirewallPolicyDialogTarget =
    /** From a node's page, the new policy starts with that node's tags. */
    | { mode: 'new'; nodeTags?: string[] }
    | { mode: 'edit'; policy: FirewallPolicy }

const blank = (nodeTags?: string[]): FirewallPolicyForm => ({
    name: '',
    appliesToAllNodes: nodeTags === undefined,
    nodeTags: nodeTags ?? [],
    rules: [blankRule()],
    clientsCanDisable: false,
    clientNote: '',
    exemptServers: [],
})

const toForm = (policy: FirewallPolicy): FirewallPolicyForm => ({
    name: policy.name,
    appliesToAllNodes: policy.appliesToAllNodes,
    nodeTags: policy.nodeTags,
    rules: policy.rules.map(ruleToForm),
    clientsCanDisable: policy.clientsCanDisable,
    clientNote: policy.clientNote ?? '',
    exemptServers: policy.exemptServers,
})

const TagsField = () => {
    const { t } = useLingui()
    const tags = useWatch({ name: 'nodeTags' }) as string[]
    const { data: suggestions } = useNodeTags()
    const { data: nodes } = useNodes({ perPage: 100 })

    const count = nodes?.items.filter(node =>
        tags.every(tag => node.tags.includes(tag))
    ).length

    const matches =
        tags.length === 0 || count === undefined
            ? undefined
            : count === 0
              ? t`No node has these tags`
              : plural(count, {
                    one: '# node has these tags',
                    other: '# nodes have these tags',
                })

    return (
        <div className='-mt-2'>
            <TagsForm
                name='nodeTags'
                placeholder='fra, nvme'
                suggestions={suggestions}
                description={matches}
            />
        </div>
    )
}

const AppliesTo = () => {
    const { t } = useLingui()
    const allNodes = useWatch({ name: 'appliesToAllNodes' }) as boolean

    return (
        <>
            <FormField
                name='appliesToAllNodes'
                render={({ field }) => (
                    <FormItem>
                        <FormLabel>{t`Applies to`}</FormLabel>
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
                                    {t`All nodes`}
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value='tagged'
                                    className='flex-1'
                                >
                                    {t`Tagged nodes`}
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
    target: FirewallPolicyDialogTarget | null
    close: () => void
}

/** New firewall policy and editing one (New firewall policy board). */
const FirewallPolicyDialog = ({ target, close }: Props) => {
    const { t } = useLingui()

    // Kept past close, so the title doesn't change while it fades out.
    const shown = useRef(target)
    if (target) shown.current = target
    const policy =
        shown.current?.mode === 'edit' ? shown.current.policy : undefined

    const form = useForm<FirewallPolicyForm>({
        resolver: zodResolver(
            firewallPolicySchema
        ) as unknown as Resolver<FirewallPolicyForm>,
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

    const submit = async (values: FirewallPolicyForm) => {
        try {
            if (policy) {
                await updateFirewallPolicy(policy.uuid, values)
            } else {
                await createFirewallPolicy(values)
            }

            await refreshFirewallPolicies()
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
            <ResponsiveDialogContent className='sm:max-w-[680px]'>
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
                            <PolicyRulesField />
                            <div className='flex flex-col gap-1.5'>
                                <span className='text-hint text-foreground font-medium'>
                                    {t`Clients can`}
                                </span>
                                <CheckboxForm
                                    name='clientsCanDisable'
                                    label={t`Turn it off`}
                                />
                            </div>
                            <TextareaForm
                                name='clientNote'
                                label={t`Note for clients`}
                                rows={2}
                            />
                            <ExemptServersField />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className='mt-4'>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant='ghost' type='button'>
                                        {t`Cancel`}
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

export default FirewallPolicyDialog
