import AuthenticatorController from '@/wayfinder/actions/App/Http/Controllers/Client/AuthenticatorController'
import ConfirmedTwoFactorAuthenticationController from '@/wayfinder/actions/Laravel/Fortify/Http/Controllers/ConfirmedTwoFactorAuthenticationController'
import TwoFactorAuthenticationController from '@/wayfinder/actions/Laravel/Fortify/Http/Controllers/TwoFactorAuthenticationController'
import { queryOptions, useQuery } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

export interface AuthenticatorQrCode {
    svg: string
    url: string
}

// These endpoints are served by Fortify controllers that also expose the
// stock `/user/*` routes, so Wayfinder emits URI-keyed dictionaries — reference
// the `/api/client/account/authenticator/*` route explicitly.
const enableRoute =
    TwoFactorAuthenticationController.store[
        '/api/client/account/authenticator/enable'
    ]
const disableRoute =
    TwoFactorAuthenticationController.destroy[
        '/api/client/account/authenticator/disable'
    ]
const confirmRoute =
    ConfirmedTwoFactorAuthenticationController.store[
        '/api/client/account/authenticator/confirm'
    ]

export const isAuthenticatorEnabled = async (): Promise<boolean> => {
    const { data } = await apiFetch<DataResponse<{ enabled: boolean }>>(
        AuthenticatorController.status()
    )

    return data.enabled
}

export const getSecretKey = async (): Promise<string> => {
    // eslint-disable-next-line camelcase
    const { data } = await apiFetch<DataResponse<{ secret_key: string }>>(
        AuthenticatorController.secretKey()
    )

    return data.secret_key
}

export const getQrCode = async (): Promise<AuthenticatorQrCode> =>
    (
        await apiFetch<DataResponse<AuthenticatorQrCode>>(
            AuthenticatorController.qrCode()
        )
    ).data

/**
 * The QR code and secret key are deliberately absent here. They describe one
 * setup attempt, not durable server state: `enable` mints a fresh secret
 * whenever the account has none, so a cached QR can outlive the secret it
 * encodes. Cached, re-entering setup painted the previous attempt's QR from the
 * cache while refetching behind it — a window in which scanning seeded the
 * authenticator with a dead secret and every code it produced was rejected.
 * AuthenticatorSetup fetches both with getQrCode()/getSecretKey() into
 * component state instead.
 */
export const authenticatorQueries = {
    all: () => ['account', 'authenticator'] as const,
    enabled: () =>
        queryOptions({
            queryKey: [...authenticatorQueries.all(), 'enabled'] as const,
            queryFn: isAuthenticatorEnabled,
        }),
}

export const useIsAuthenticatorEnabled = () =>
    useQuery(authenticatorQueries.enabled())

export const enableAuthenticator = async (force?: boolean): Promise<void> => {
    await apiFetch(enableRoute(), { body: { force } })
}

/**
 * Proves the user scanned the secret. Until this lands the secret exists but
 * two factor is not enabled, so an abandoned setup never gates their next login.
 */
export const confirmAuthenticator = async (code: string): Promise<void> => {
    await apiFetch(confirmRoute(), { body: { code } })
}

export const disableAuthenticator = async (): Promise<void> => {
    await apiFetch(disableRoute())
}
