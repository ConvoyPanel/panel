import {
    type ApiKey,
    type ApiKeyCreateInput,
    apiKeyCreateSchema,
    apiKeyQueries,
    apiKeyScopes,
    createApiKey,
} from '@/features/account/api-keys/api.ts'
import { tokenExpiryOptions } from '@/features/tokens/expiry.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import CopyValue from '@/components/ui/CopyValue.tsx'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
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
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const defaultValues: ApiKeyCreateInput = {
    name: '',
    scope: 'servers:*',
    expiresIn: 'never',
}

interface Props {
    open: boolean
    onOpenChange: (open: boolean) => void
}

const ApiKeyCreateDialog = ({ open, onOpenChange }: Props) => {
    const { t, i18n } = useLingui()
    const mutate = useQueryMutator<ApiKey[]>(apiKeyQueries.all())
    const [plainTextToken, setPlainTextToken] = useState<string | null>(null)

    const form = useForm<ApiKeyCreateInput>({
        resolver: zodResolver(apiKeyCreateSchema),
        defaultValues,
    })

    const { mutateAsync: trigger } = useMutation({
        mutationFn: createApiKey,
        onSuccess: async ({ key, plainTextToken }) => {
            await mutate(keys => (keys ? [key, ...keys] : keys), false)
            setPlainTextToken(plainTextToken)
            toast.add({ title: t`Token created`, type: 'success' })
        },
        onError: e => {
            if (
                !handleFormErrors(e, form.setError, {
                    'abilities': 'scope',
                    'abilities.0': 'scope',
                    'expires_at': 'expiresIn',
                })
            ) {
                toast.add({
                    title: t`Couldn't create the token`,
                    type: 'error',
                })
            }
        },
    })

    const close = (next: boolean) => {
        if (next) return
        onOpenChange(false)
    }

    const onOpenChangeComplete = (next: boolean) => {
        if (next) return

        form.reset(defaultValues)
        setPlainTextToken(null)
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={close}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogContent>
                {plainTextToken ? (
                    <>
                        <ResponsiveDialogHeader>
                            <ResponsiveDialogTitle>
                                <Trans>Token created</Trans>
                            </ResponsiveDialogTitle>
                            <ResponsiveDialogDescription>
                                <Trans>
                                    Copy the token now. It isn't shown again.
                                </Trans>
                            </ResponsiveDialogDescription>
                        </ResponsiveDialogHeader>

                        <ResponsiveDialogBody>
                            <CopyValue
                                variant={'field'}
                                label={t`token`}
                                value={plainTextToken}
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
                            >
                                <ResponsiveDialogBody>
                                    <FieldGroup>
                                        <InputForm
                                            name={'name'}
                                            label={t`Name`}
                                            placeholder={t`Deploy CLI`}
                                        />
                                        <div
                                            className={
                                                'grid gap-4 sm:grid-cols-2 sm:gap-3'
                                            }
                                        >
                                            <SelectForm
                                                name={'scope'}
                                                label={t`Access`}
                                                items={apiKeyScopes.map(
                                                    scope => ({
                                                        value: scope.value,
                                                        label: i18n._(
                                                            scope.label
                                                        ),
                                                    })
                                                )}
                                            />
                                            <SelectForm
                                                name={'expiresIn'}
                                                label={t`Expires`}
                                                items={tokenExpiryOptions.map(
                                                    option => ({
                                                        value: option.value,
                                                        label: i18n._(
                                                            option.label
                                                        ),
                                                    })
                                                )}
                                            />
                                        </div>
                                    </FieldGroup>
                                </ResponsiveDialogBody>
                                <ResponsiveDialogFooter className={'mt-4'}>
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
                {/* Minting a token now needs a confirmed identity server-side:
                    the token outlives this session, so a live cookie alone must
                    not be enough. Nested inside the content on purpose: Base UI
                    gives it no backdrop of its own, so this dialog stays visible
                    underneath rather than being torn down behind the gate. */}
                <AuthDialog onCancel={() => close(false)} />
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ApiKeyCreateDialog
