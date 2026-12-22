import {
    type TokenInput,
    createToken,
    tokenSchema,
} from '@/features/tokens/api.ts'
import { tokenExpiryOptions } from '@/features/tokens/expiry.ts'
import {
    type ApiKey,
    type PaginatedApiKeys,
    TOKEN_RESOURCES,
    resourceLabels,
} from '@/features/tokens/types.ts'
import type { Mutator } from '@/types/query.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import CopyValue from '@/components/ui/CopyValue.tsx'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm, TextareaForm } from '@/components/ui/Forms'
import SelectForm from '@/components/ui/Forms/SelectForm'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const scopeItems = [
    { value: 'none', label: msg`No access` },
    { value: 'read', label: msg`Read only` },
    { value: 'write', label: msg`Read and write` },
]

const defaultValues: TokenInput = {
    name: '',
    fullAccess: true,
    allowedNetworks: '',
    expiresIn: 'never',
    scopes: Object.fromEntries(
        TOKEN_RESOURCES.map(resource => [resource, 'none'])
    ) as TokenInput['scopes'],
}

interface Props {
    mutate: Mutator<PaginatedApiKeys>
}

const CreateTokenModal = ({ mutate }: Props) => {
    const { t, i18n } = useLingui()
    const [open, setOpen] = useState(false)
    const [created, setCreated] = useState<ApiKey | null>(null)

    const form = useForm<TokenInput>({
        resolver: zodResolver(tokenSchema),
        defaultValues,
    })

    const fullAccess = form.watch('fullAccess')

    const { mutateAsync: trigger } = useMutation({
        mutationFn: createToken,
        // The list takes the new row when the dialog closes, not now: on an
        // empty list this dialog's trigger is the empty state's button, and
        // the row arriving would swap the page to the table and unmount the
        // dialog while it still shows the one copy of the token.
        onSuccess: token => setCreated(token),
        onError: e => {
            if (
                !handleFormErrors(e, form.setError, {
                    expires_at: 'expiresIn',
                })
            ) {
                toast.add({
                    title: t`Couldn't create the token`,
                    type: 'error',
                })
            }
        },
    })

    const onOpenChange = (next: boolean) => {
        setOpen(next)
        if (next) return

        if (created) {
            void mutate(data => {
                if (!data) return
                return {
                    items: [created, ...data.items],
                    pagination: {
                        ...data.pagination,
                        total: data.pagination.total + 1,
                    },
                }
            }, false)
        }
    }

    const onOpenChangeComplete = (next: boolean) => {
        if (next) return

        form.reset(defaultValues)
        setCreated(null)
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={onOpenChange}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger
                render={
                    <Button>
                        <IconPlus className={'size-4'} />
                        <Trans>Create token</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                {created ? (
                    <>
                        <ResponsiveDialogHeader>
                            <ResponsiveDialogTitle>
                                <Trans>Token created</Trans>
                            </ResponsiveDialogTitle>
                            <ResponsiveDialogDescription>
                                <Trans>
                                    Copy it now. It won't be shown again.
                                </Trans>
                            </ResponsiveDialogDescription>
                        </ResponsiveDialogHeader>
                        <ResponsiveDialogBody>
                            <CopyValue
                                variant={'field'}
                                label={t`token`}
                                value={created.plainTextToken ?? ''}
                                className={'font-mono'}
                            />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter>
                            <ResponsiveDialogClose
                                render={
                                    <Button>
                                        <Trans>Done</Trans>
                                    </Button>
                                }
                            />
                        </ResponsiveDialogFooter>
                    </>
                ) : (
                    <>
                        <ResponsiveDialogHeader>
                            <ResponsiveDialogTitle>
                                <Trans>Create token</Trans>
                            </ResponsiveDialogTitle>
                        </ResponsiveDialogHeader>
                        <Form {...form}>
                            <form
                                onSubmit={form.handleSubmit(data =>
                                    // onError has shown the failure.
                                    trigger(data).catch(() => {})
                                )}
                                className={'contents'}
                            >
                                <ResponsiveDialogBody
                                    className={'flex flex-col gap-4'}
                                >
                                    <InputForm
                                        name={'name'}
                                        label={t`Name`}
                                        placeholder={t`e.g. Deploy bot`}
                                    />
                                    <SelectForm
                                        name={'expiresIn'}
                                        label={t`Expiration`}
                                        items={tokenExpiryOptions.map(
                                            option => ({
                                                value: option.value,
                                                label: i18n._(option.label),
                                            })
                                        )}
                                    />
                                    <CheckboxForm
                                        name={'fullAccess'}
                                        label={t`Full access`}
                                        description={t`Turn off to choose access per resource.`}
                                    />
                                    {!fullAccess && (
                                        <div
                                            className={
                                                'grid gap-x-3 gap-y-4 sm:grid-cols-2'
                                            }
                                        >
                                            {TOKEN_RESOURCES.map(resource => (
                                                <SelectForm
                                                    key={resource}
                                                    name={`scopes.${resource}`}
                                                    label={i18n._(
                                                        resourceLabels[resource]
                                                    )}
                                                    items={scopeItems.map(
                                                        item => ({
                                                            value: item.value,
                                                            label: i18n._(
                                                                item.label
                                                            ),
                                                        })
                                                    )}
                                                />
                                            ))}
                                        </div>
                                    )}
                                    <TextareaForm
                                        name={'allowedNetworks'}
                                        label={t`Network access`}
                                        placeholder={
                                            '203.0.113.10\n2001:db8::/48'
                                        }
                                        rows={5}
                                        description={t`One IPv4 or IPv6 address or CIDR range per line. Leave empty to allow any address.`}
                                    />
                                </ResponsiveDialogBody>
                                <ResponsiveDialogFooter>
                                    <ResponsiveDialogClose
                                        render={
                                            <Button
                                                variant={'ghost'}
                                                type={'button'}
                                            >
                                                <Trans>Cancel</Trans>
                                            </Button>
                                        }
                                    />
                                    <FormButton>
                                        <Trans>Create token</Trans>
                                    </FormButton>
                                </ResponsiveDialogFooter>
                            </form>
                        </Form>
                    </>
                )}
                {/* Not while the new token is showing: a confirmation that
                    lapses then would close over the only copy of it. */}
                {!created && (
                    <AuthDialog onCancel={() => onOpenChange(false)} />
                )}
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateTokenModal
