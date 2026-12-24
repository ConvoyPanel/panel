import {
    OAUTH_PROVIDERS,
    type OAuthProvider,
    type OAuthProviderSettings,
    type OAuthSettings,
    type OAuthSettingsForm,
    oauthSettingsQuery,
    oauthSettingsSchema,
    updateOAuthSettings,
    useOAuthSettings,
} from '@/features/settings/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm, useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import CopyValue from '@/components/ui/CopyValue.tsx'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, SwitchRow } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const formFrom = (settings: OAuthSettings): OAuthSettingsForm => {
    const provider = (data: OAuthProviderSettings) => ({
        enabled: data.enabled,
        clientId: data.clientId,
        clientSecret: '',
        trustEmail: data.trustEmail,
    })

    return {
        registration: settings.registration,
        google: provider(settings.providers.google),
        github: provider(settings.providers.github),
        gitlab: provider(settings.providers.gitlab),
        oidc: provider(settings.providers.oidc),
        oidcLabel: settings.providers.oidc.label,
        oidcBaseUrl: settings.oidcBaseUrl,
        oidcScopes: settings.oidcScopes,
        oidcAuthUrl: settings.oidcAuthUrl,
        oidcTokenUrl: settings.oidcTokenUrl,
        oidcUserinfoUrl: settings.oidcUserinfoUrl,
    }
}

const ProviderCard = ({
    provider,
    data,
}: {
    provider: OAuthProvider
    data: OAuthProviderSettings
}) => {
    const { t } = useLingui()
    const enabled = useWatch({ name: `${provider}.enabled` })
    const { label } = data

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    {provider === 'oidc' ? 'OpenID Connect' : data.label}
                </CardTitle>
            </CardHeader>
            <CardContent variant={'flush'}>
                <SwitchRow
                    name={`${provider}.enabled`}
                    label={t`Show on the sign-in page`}
                    description={
                        provider === 'oidc'
                            ? t`Users can sign in with your identity provider.`
                            : t`Users can sign in with ${label}.`
                    }
                />
                {enabled && (
                    <SwitchRow
                        name={`${provider}.trustEmail`}
                        label={t`Trust this provider's email addresses`}
                        description={t`An identity with a verified email signs in to the account with that email, without its password or second factor. Off, the account's owner signs in once to link it.`}
                    />
                )}
            </CardContent>
            {enabled && (
                <CardContent className={'border-t'}>
                    <FieldGroup>
                        {provider === 'oidc' && (
                            <InputForm
                                name={'oidcLabel'}
                                label={t`Button label`}
                                placeholder={'OpenID Connect'}
                            />
                        )}
                        <div
                            className={'grid items-start gap-3 sm:grid-cols-2'}
                        >
                            <InputForm
                                name={`${provider}.clientId`}
                                label={t`Client ID`}
                                autoComplete={'off'}
                            />
                            <InputForm
                                name={`${provider}.clientSecret`}
                                label={t`Client secret`}
                                type={'password'}
                                autoComplete={'new-password'}
                                placeholder={
                                    data.clientSecretSet
                                        ? '••••••••••••'
                                        : undefined
                                }
                                description={
                                    data.clientSecretSet
                                        ? t`Leave blank to keep the current secret.`
                                        : undefined
                                }
                            />
                        </div>
                        {provider === 'oidc' && (
                            <>
                                <InputForm
                                    name={'oidcBaseUrl'}
                                    technical
                                    label={t`Issuer URL`}
                                    placeholder={
                                        'https://sso.example.com/realms/main'
                                    }
                                    description={t`The endpoints are read from its /.well-known/openid-configuration.`}
                                />
                                <InputForm
                                    name={'oidcScopes'}
                                    technical
                                    label={t`Scopes`}
                                    placeholder={'profile,email'}
                                    description={t`Separated by commas. openid is always asked for.`}
                                />
                                <div
                                    className={
                                        'grid items-start gap-3 sm:grid-cols-3'
                                    }
                                >
                                    <InputForm
                                        name={'oidcAuthUrl'}
                                        technical
                                        label={t`Authorization endpoint`}
                                    />
                                    <InputForm
                                        name={'oidcTokenUrl'}
                                        technical
                                        label={t`Token endpoint`}
                                    />
                                    <InputForm
                                        name={'oidcUserinfoUrl'}
                                        technical
                                        label={t`Userinfo endpoint`}
                                    />
                                </div>
                                <p className={'text-muted-foreground text-sm'}>
                                    <Trans>
                                        Set the endpoints only for a provider
                                        whose discovery doesn’t work.
                                    </Trans>
                                </p>
                            </>
                        )}
                        <Field>
                            <FieldLabel>
                                <Trans>Redirect URI</Trans>
                            </FieldLabel>
                            <CopyValue
                                variant={'field'}
                                label={t`redirect URI`}
                                value={data.callbackUrl}
                            />
                        </Field>
                    </FieldGroup>
                </CardContent>
            )}
        </Card>
    )
}

const SignInSettingsPage = () => {
    const { t } = useLingui()
    const { data: settings, isLoading } = useOAuthSettings()
    const mutateSettings = useQueryMutator(oauthSettingsQuery().queryKey)

    const form = useForm<OAuthSettingsForm>({
        resolver: zodResolver(oauthSettingsSchema),
    })

    useEffect(() => {
        if (settings) form.reset(formFrom(settings))
    }, [form, settings])

    const submit = async (payload: OAuthSettingsForm) => {
        const secretsTouched = OAUTH_PROVIDERS.filter(
            provider => form.getFieldState(`${provider}.clientSecret`).isDirty
        )

        try {
            const updated = await updateOAuthSettings({
                payload,
                secretsTouched,
            })
            await mutateSettings(() => updated)
            form.reset(formFrom(updated))
            toast.add({
                title: t`Single sign-on settings updated`,
                type: 'success',
            })
        } catch (e) {
            const mapping: Record<string, string> = {
                'providers.oidc.label': 'oidcLabel',
                'oidc_base_url': 'oidcBaseUrl',
                'oidc_scopes': 'oidcScopes',
                'oidc_auth_url': 'oidcAuthUrl',
                'oidc_token_url': 'oidcTokenUrl',
                'oidc_userinfo_url': 'oidcUserinfoUrl',
            }
            for (const provider of OAUTH_PROVIDERS) {
                mapping[`providers.${provider}.client_id`] =
                    `${provider}.clientId`
                mapping[`providers.${provider}.client_secret`] =
                    `${provider}.clientSecret`
                mapping[`providers.${provider}.trust_email`] =
                    `${provider}.trustEmail`
            }

            if (!handleFormErrors(e, form.setError, mapping)) {
                toast.add({
                    title: t`Couldn't update the single sign-on settings`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Single sign-on</Trans>
            </Heading>
            {isLoading || !settings ? (
                <Skeleton className={'rounded-tray h-96'} />
            ) : (
                <Form {...form} permission='settings.manage'>
                    <form
                        noValidate
                        className={'flex flex-col gap-5'}
                        onSubmit={form.handleSubmit(submit)}
                    >
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Accounts</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'registration'}
                                    label={t`Create accounts`}
                                    description={t`An identity that matches no user gets a new account. It is never an admin.`}
                                />
                            </CardContent>
                        </Card>

                        {OAUTH_PROVIDERS.map(provider => (
                            <ProviderCard
                                key={provider}
                                provider={provider}
                                data={settings.providers[provider]}
                            />
                        ))}

                        <div className={'flex justify-end'}>
                            <FormButton disabled={!form.formState.isDirty}>
                                <Trans>Save changes</Trans>
                            </FormButton>
                        </div>
                    </form>
                </Form>
            )}
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/settings/sign-in')({
    component: SignInSettingsPage,
})
