import {
    AdvancedFields,
    CadenceFields,
} from '@/features/backup-schedules/components/CadenceFields.tsx'
import {
    cadenceDefaults,
    cadenceToForm,
} from '@/features/backup-schedules/schema.ts'
import AppliesToField from '@/features/policies/components/AppliesToField.tsx'
import { blankTarget, targetToForm } from '@/features/policies/target.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { AxiosError } from 'axios'
import { useEffect, useRef } from 'react'
import { type Resolver, useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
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
    ...blankTarget(nodeTags),
    ...cadenceDefaults,
    clientsCanChange: false,
    clientsCanDisable: false,
    mode: 'snapshot',
    compressionType: 'zstd',
})

const toForm = (policy: BackupPolicy): PolicyForm => ({
    name: policy.name,
    ...targetToForm(policy),
    ...cadenceToForm(policy),
    clientsCanChange: policy.clientsCanChange,
    clientsCanDisable: policy.clientsCanDisable,
    mode: policy.mode,
    compressionType: policy.compressionType,
})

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
                            <AppliesToField />
                            <CadenceFields />
                            <div className='flex flex-col gap-1.5'>
                                <span className='text-hint text-foreground font-medium'>
                                    <Trans>Customers can</Trans>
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
