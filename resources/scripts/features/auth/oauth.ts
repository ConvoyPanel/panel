import { t } from '@lingui/core/macro'

// OAuth/OIDC federated login helpers. The provider list is injected into `window.SiteConfiguration`
// by the server (IndexController) and only ever contains enabled + configured providers.
// `OAuthProvider` is a global type declared in globals.d.ts.

export const oauthProviders = (): OAuthProvider[] =>
    window.SiteConfiguration?.oauthProviders ?? []

/**
 * Build the URL that starts a provider handshake. This is a full-page browser navigation (the OAuth
 * redirect flow can't ride on `fetch`), optionally carrying the SPA path to land on after login.
 */
export const oauthRedirectUrl = (
    providerId: string,
    intended?: string
): string => {
    const base = `/api/auth/oauth/${encodeURIComponent(providerId)}/redirect`

    return intended ? `${base}?intended=${encodeURIComponent(intended)}` : base
}

/** Why a sign-in link from another system, such as a billing panel, didn't sign the person in. */
export const linkErrorMessage = (code: string): string => {
    switch (code) {
        case 'link_used':
            return t`That sign-in link has already been used. Sign in here, or open the link again from where you got it.`
        case 'link_expired':
            return t`That sign-in link has expired. Sign in here, or open the link again from where you got it.`
        case 'account_suspended':
            return t`This account is suspended.`
        default:
            return t`That sign-in link doesn't work. Sign in here, or open the link again from where you got it.`
    }
}

/** Human-readable copy for the `oauth_error` codes the callback can redirect back with. */
export const oauthErrorMessage = (code: string): string => {
    switch (code) {
        case 'oauth_account_not_provisioned':
            return t`No Convoy account is linked to that identity. Ask an administrator to create your account, or sign in and connect the provider from your account settings.`
        case 'oauth_identity_already_linked':
            return t`That account is already linked to a different Convoy user.`
        case 'oauth_invalid_state':
            return t`The single sign-on request expired or was invalid. Try again.`
        case 'oauth_provider_not_enabled':
            return t`That single sign-on provider is not available.`
        case 'account_suspended':
            return t`This account is suspended.`
        case 'identity_not_confirmed':
            return t`The provider wasn't connected because your identity wasn't confirmed. Select Connect to try again.`
        default:
            return t`Single sign-on failed. Try again.`
    }
}
