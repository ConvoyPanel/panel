declare module '*.png'
declare module '*.svg'
declare module '*.jpeg'
declare module '*.jpg'

declare module '*.po' {
    import type { Messages } from '@lingui/core'

    export const messages: Messages
}

interface OAuthProvider {
    id: string
    label: string
}

interface SiteConfiguration {
    version: string
    oauthProviders: OAuthProvider[]
    /** Whether to count page views for the telemetry report. */
    telemetry: boolean
    /** Whether the sign-in page links to "Forgot password?". */
    passwordResets: boolean
    /** The languages a person can pick on their profile, by BCP 47 tag. */
    locales: string[]
}

interface Window {
    SiteConfiguration?: SiteConfiguration
}

declare module '*.module.css' {
    const classes: { [key: string]: string }
    export default classes
}
