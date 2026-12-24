import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    BYTES_PER_MB,
    overagePenaltyFields,
    refineOveragePenalty,
} from '@/features/bandwidth/overage-penalty.ts'
import { parseNameservers } from '@/utils/nameservers.ts'
import AccountSettingsController from '@/wayfinder/actions/App/Http/Controllers/Admin/Settings/AccountSettingsController'
import AnchorSettingsController from '@/wayfinder/actions/App/Http/Controllers/Admin/Settings/AnchorSettingsController'
import BandwidthSettingsController from '@/wayfinder/actions/App/Http/Controllers/Admin/Settings/BandwidthSettingsController'
import MailSettingsController from '@/wayfinder/actions/App/Http/Controllers/Admin/Settings/MailSettingsController'
import NameserverSettingsController from '@/wayfinder/actions/App/Http/Controllers/Admin/Settings/NameserverSettingsController'
import OAuthSettingsController from '@/wayfinder/actions/App/Http/Controllers/Admin/Settings/OAuthSettingsController'
import PermissionSettingsController from '@/wayfinder/actions/App/Http/Controllers/Admin/Settings/PermissionSettingsController'
import TelemetrySettingsController from '@/wayfinder/actions/App/Http/Controllers/Admin/Settings/TelemetrySettingsController'
import { t } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'

export type BandwidthSettings = App.Data.Admin.Settings.BandwidthSettingsData

// BandwidthSettingsController is served under both the panel (`/api/admin`) and
// Application (`/api/application`) prefixes, so Wayfinder emits URI-keyed
// dictionaries — reference the admin route explicitly.
const showRoute =
    BandwidthSettingsController.show['/api/admin/settings/bandwidth']
const updateRoute =
    BandwidthSettingsController.update['/api/admin/settings/bandwidth']

/**
 * The global tier is the bottom of the cascade, so there's no "inherit" mode
 * here — only the action and (for a throttle) its rate.
 */
export const bandwidthSettingsSchema = refineOveragePenalty(
    z.object({
        overagePenaltyAction: overagePenaltyFields.overagePenaltyAction,
        overagePenaltyRate: overagePenaltyFields.overagePenaltyRate,
        // `refineOveragePenalty` only requires a rate in "custom" mode; the
        // global tier is always concrete, so pin the mode to satisfy it.
        overagePenaltyMode: z.literal('custom').default('custom'),
        sendUsageEmails: z.boolean(),
    })
)

const getBandwidthSettings = async (): Promise<BandwidthSettings> =>
    (await apiFetch<DataResponse<BandwidthSettings>>(showRoute())).data

export const settingsQueries = {
    all: () => ['admin', 'settings'] as const,
    bandwidth: () =>
        queryOptions({
            queryKey: [...settingsQueries.all(), 'bandwidth'] as const,
            queryFn: getBandwidthSettings,
        }),
}

export const useBandwidthSettings = () => useQuery(settingsQueries.bandwidth())

export const updateBandwidthSettings = async (
    payload: z.infer<typeof bandwidthSettingsSchema>
): Promise<BandwidthSettings> => {
    const res = await apiFetch<DataResponse<BandwidthSettings>>(updateRoute(), {
        body: {
            overage_penalty:
                payload.overagePenaltyAction === 'disconnect'
                    ? { action: 'disconnect' }
                    : {
                          action: 'throttle',
                          rate: Math.round(
                              Number(payload.overagePenaltyRate) * BYTES_PER_MB
                          ),
                      },
            send_usage_emails: payload.sendUsageEmails,
        },
    })

    return res.data
}

// --- Nameservers ------------------------------------------------------------

export type NameserverSettings = App.Data.Admin.Settings.NameserverSettingsData

const nameserverShowRoute =
    NameserverSettingsController.show['/api/admin/settings/nameservers']
const nameserverUpdateRoute =
    NameserverSettingsController.update['/api/admin/settings/nameservers']

/** Up to three addresses of one family in a field, with spaces between them. */
const nameserverList = (family: 'ipv4' | 'ipv6') =>
    z.string().superRefine((value, context) => {
        const list = parseNameservers(value) ?? []
        const address = family === 'ipv4' ? z.ipv4() : z.ipv6()
        const wrong = list.find(entry => !address.safeParse(entry).success)

        if (list.length === 0) {
            context.addIssue({ code: 'custom', message: t`Required` })
        } else if (wrong) {
            context.addIssue({
                code: 'custom',
                message:
                    family === 'ipv4'
                        ? t`${wrong} isn't an IPv4 address.`
                        : t`${wrong} isn't an IPv6 address.`,
            })
        } else if (list.length > 3) {
            context.addIssue({
                code: 'custom',
                message: t`Enter no more than 3.`,
            })
        }
    })

export const nameserverSettingsSchema = z.object({
    ipv4: nameserverList('ipv4'),
    ipv6: nameserverList('ipv6'),
})

const getNameserverSettings = async (): Promise<NameserverSettings> =>
    (await apiFetch<DataResponse<NameserverSettings>>(nameserverShowRoute()))
        .data

export const nameserverSettingsQuery = () =>
    queryOptions({
        queryKey: [...settingsQueries.all(), 'nameservers'] as const,
        queryFn: getNameserverSettings,
    })

export const useNameserverSettings = () => useQuery(nameserverSettingsQuery())

export const updateNameserverSettings = async (
    payload: z.infer<typeof nameserverSettingsSchema>
): Promise<NameserverSettings> =>
    (
        await apiFetch<DataResponse<NameserverSettings>>(
            nameserverUpdateRoute(),
            {
                body: {
                    ipv4: parseNameservers(payload.ipv4),
                    ipv6: parseNameservers(payload.ipv6),
                },
            }
        )
    ).data

// --- Anchor -----------------------------------------------------------------

export type AnchorSettings = App.Data.Admin.Settings.AnchorSettingsData

const anchorShowRoute =
    AnchorSettingsController.show['/api/admin/settings/anchor']
const anchorUpdateRoute =
    AnchorSettingsController.update['/api/admin/settings/anchor']

/**
 * Blank is meaningful here, unlike the bandwidth tier: it means "fall through
 * to the panel's own URL", which is correct whenever that address resolves.
 */
export const anchorSettingsSchema = z.object({
    panelUrl: z.union([z.url(), z.literal('')]),
    /** A relay's id, or `none` to send consoles straight to the agent. */
    defaultRelayId: z.string(),
})

const getAnchorSettings = async (): Promise<AnchorSettings> =>
    (await apiFetch<DataResponse<AnchorSettings>>(anchorShowRoute())).data

export const anchorSettingsQuery = () =>
    queryOptions({
        queryKey: [...settingsQueries.all(), 'anchor'] as const,
        queryFn: getAnchorSettings,
    })

export const useAnchorSettings = () => useQuery(anchorSettingsQuery())

export const updateAnchorSettings = async (
    payload: z.infer<typeof anchorSettingsSchema>
): Promise<AnchorSettings> =>
    (
        await apiFetch<DataResponse<AnchorSettings>>(anchorUpdateRoute(), {
            body: {
                panel_url: payload.panelUrl === '' ? null : payload.panelUrl,
                default_relay_id:
                    payload.defaultRelayId === 'none'
                        ? null
                        : Number(payload.defaultRelayId),
            },
        })
    ).data

// --- Accounts ---------------------------------------------------------------

export type AccountSettings = App.Data.Admin.Settings.AccountSettingsData

const accountShowRoute =
    AccountSettingsController.show['/api/admin/settings/account']
const accountUpdateRoute =
    AccountSettingsController.update['/api/admin/settings/account']

/**
 * What a non-admin may change about their own account, and which account
 * emails the panel sends. Plain booleans rather than a per-account policy: the
 * panel has one role bit and no groups, so there is nothing below the install
 * to scope them to.
 */
export const accountSettingsSchema = z.object({
    allowNameChange: z.boolean(),
    allowEmailChange: z.boolean(),
    allowPasswordChange: z.boolean(),
    allowAvatarChange: z.boolean(),
    allowPasswordReset: z.boolean(),
    sendServerReadyEmail: z.boolean(),
    revealStaffIdentity: z.boolean(),
})

const getAccountSettings = async (): Promise<AccountSettings> =>
    (await apiFetch<DataResponse<AccountSettings>>(accountShowRoute())).data

export const accountSettingsQuery = () =>
    queryOptions({
        queryKey: [...settingsQueries.all(), 'account'] as const,
        queryFn: getAccountSettings,
    })

export const useAccountSettings = () => useQuery(accountSettingsQuery())

export const updateAccountSettings = async (
    payload: z.infer<typeof accountSettingsSchema>
): Promise<AccountSettings> =>
    (
        await apiFetch<DataResponse<AccountSettings>>(accountUpdateRoute(), {
            body: {
                allow_name_change: payload.allowNameChange,
                allow_email_change: payload.allowEmailChange,
                allow_password_change: payload.allowPasswordChange,
                allow_avatar_change: payload.allowAvatarChange,
                allow_password_reset: payload.allowPasswordReset,
                send_server_ready_email: payload.sendServerReadyEmail,
                reveal_staff_identity: payload.revealStaffIdentity,
            },
        })
    ).data

// --- Mail -------------------------------------------------------------------

export type MailSettings = App.Data.Admin.Settings.MailSettingsData
export type MailEncryption = App.Enums.Mail.MailEncryption

const mailShowRoute = MailSettingsController.show['/api/admin/settings/mail']
const mailUpdateRoute =
    MailSettingsController.update['/api/admin/settings/mail']
const mailTestRoute =
    MailSettingsController.test['/api/admin/settings/mail/test']
const mailSkipRoute =
    MailSettingsController.skip['/api/admin/settings/mail/skip']

/**
 * Blank host means "not set here", handing delivery back to MAIL_* in the
 * environment — so the rest of the form is only required once a host is given.
 * The same conditional shape the server validates with `required_with:host`.
 */
export const mailSettingsSchema = z
    .object({
        host: z.string().trim(),
        port: z.coerce.number().int().max(65535),
        username: z.string().trim(),
        // Never populated from the server: the API is write-only on this field.
        // An untouched field submits nothing and the stored secret survives.
        password: z.string(),
        encryption: z.enum(['tls', 'ssl', 'none']),
        acceptSelfSignedCertificate: z.boolean(),
        fromAddress: z.string().trim(),
        fromName: z.string().trim(),
    })
    .superRefine((value, ctx) => {
        if (value.host === '') return

        if (value.port < 1) {
            ctx.addIssue({
                code: 'custom',
                path: ['port'],
                message: t`Enter a port.`,
            })
        }

        if (!z.email().safeParse(value.fromAddress).success) {
            ctx.addIssue({
                code: 'custom',
                path: ['fromAddress'],
                message: t`Enter the address mail should be sent from.`,
            })
        }

        if (value.fromName === '') {
            ctx.addIssue({
                code: 'custom',
                path: ['fromName'],
                message: t`Enter the name mail should be sent from.`,
            })
        }
    })

/**
 * The shape the *form* holds, not the parsed result: `port` arrives from a number
 * input as a string, so the schema coerces and input/output diverge. Typing the
 * form on the input side is the same thing the server build and disk-resize forms
 * do for their coerced fields.
 */
export type MailSettingsForm = z.input<typeof mailSettingsSchema>

/**
 * `includePassword` is the form telling us the field was actually edited. Sending
 * the key at all is what distinguishes "keep the stored secret" (omit) from
 * "clear it" (send empty), so it cannot be inferred from the value.
 */
const mailBody = (payload: MailSettingsForm, includePassword: boolean) => ({
    host: payload.host,
    // Null when mail is being turned off with the port left blank.
    port: Number(payload.port) || null,
    username: payload.username,
    encryption: payload.encryption,
    accept_self_signed_certificate: payload.acceptSelfSignedCertificate,
    from_address: payload.fromAddress,
    from_name: payload.fromName,
    ...(includePassword ? { password: payload.password } : {}),
})

const getMailSettings = async (): Promise<MailSettings> =>
    (await apiFetch<DataResponse<MailSettings>>(mailShowRoute())).data

export const mailSettingsQuery = () =>
    queryOptions({
        queryKey: [...settingsQueries.all(), 'mail'] as const,
        queryFn: getMailSettings,
    })

export const useMailSettings = () =>
    useQuery({
        ...mailSettingsQuery(),
        enabled: useAdminPermission('settings.read'),
    })

export const updateMailSettings = async ({
    payload,
    includePassword,
}: {
    payload: MailSettingsForm
    includePassword: boolean
}): Promise<MailSettings> =>
    (
        await apiFetch<DataResponse<MailSettings>>(mailUpdateRoute(), {
            body: mailBody(payload, includePassword),
        })
    ).data

/** Goes without mail, so the dashboard's setup steps stop asking for it. */
export const skipMail = async (): Promise<void> => {
    await apiFetch(mailSkipRoute())
}

/**
 * Sends through the submitted form rather than what is stored, so credentials can
 * be proven before they are committed. Resolves with the address that received it.
 */
export const testMailSettings = async ({
    payload,
    includePassword,
    recipient,
}: {
    payload: MailSettingsForm
    includePassword: boolean
    recipient?: string
}): Promise<{ recipient: string }> =>
    (
        await apiFetch<DataResponse<{ recipient: string }>>(mailTestRoute(), {
            body: {
                ...mailBody(payload, includePassword),
                ...(recipient ? { recipient } : {}),
            },
        })
    ).data

// --- Single sign-on ---------------------------------------------------------

export type OAuthSettings = App.Data.Admin.Settings.OAuthSettingsData
export type OAuthProviderSettings =
    App.Data.Admin.Settings.OAuthProviderSettingsData

export const OAUTH_PROVIDERS = ['google', 'github', 'gitlab', 'oidc'] as const
export type OAuthProvider = (typeof OAUTH_PROVIDERS)[number]

const oauthShowRoute = OAuthSettingsController.show['/api/admin/settings/oauth']
const oauthUpdateRoute =
    OAuthSettingsController.update['/api/admin/settings/oauth']

const oauthProviderSchema = z.object({
    enabled: z.boolean(),
    clientId: z.string().trim(),
    // Never filled from the server. Left alone, the stored secret stays.
    clientSecret: z.string(),
    trustEmail: z.boolean(),
})

export const oauthSettingsSchema = z.object({
    registration: z.boolean(),
    google: oauthProviderSchema,
    github: oauthProviderSchema,
    gitlab: oauthProviderSchema,
    oidc: oauthProviderSchema,
    oidcLabel: z.string().trim().max(40),
    oidcBaseUrl: z.string().trim(),
    oidcScopes: z.string().trim(),
    oidcAuthUrl: z.string().trim(),
    oidcTokenUrl: z.string().trim(),
    oidcUserinfoUrl: z.string().trim(),
})

export type OAuthSettingsForm = z.infer<typeof oauthSettingsSchema>

export const oauthSettingsQuery = () =>
    queryOptions({
        queryKey: [...settingsQueries.all(), 'oauth'] as const,
        queryFn: async () =>
            (await apiFetch<DataResponse<OAuthSettings>>(oauthShowRoute()))
                .data,
    })

export const useOAuthSettings = () => useQuery(oauthSettingsQuery())

/** `secretsTouched` lists the providers whose secret field was edited; only those are sent. */
export const updateOAuthSettings = async ({
    payload,
    secretsTouched,
}: {
    payload: OAuthSettingsForm
    secretsTouched: OAuthProvider[]
}): Promise<OAuthSettings> =>
    (
        await apiFetch<DataResponse<OAuthSettings>>(oauthUpdateRoute(), {
            body: {
                registration: payload.registration,
                providers: Object.fromEntries(
                    OAUTH_PROVIDERS.map(provider => [
                        provider,
                        {
                            enabled: payload[provider].enabled,
                            client_id: payload[provider].clientId,
                            trust_email: payload[provider].trustEmail,
                            ...(provider === 'oidc'
                                ? { label: payload.oidcLabel }
                                : {}),
                            ...(secretsTouched.includes(provider)
                                ? {
                                      client_secret:
                                          payload[provider].clientSecret,
                                  }
                                : {}),
                        },
                    ])
                ),
                oidc_base_url: payload.oidcBaseUrl,
                oidc_scopes: payload.oidcScopes,
                oidc_auth_url: payload.oidcAuthUrl,
                oidc_token_url: payload.oidcTokenUrl,
                oidc_userinfo_url: payload.oidcUserinfoUrl,
            },
        })
    ).data

// --- Permissions ------------------------------------------------------------

export type PermissionSettings = App.Data.Admin.Settings.PermissionSettingsData

const permissionShowRoute =
    PermissionSettingsController.show['/api/admin/settings/permissions']
const permissionUpdateRoute =
    PermissionSettingsController.update['/api/admin/settings/permissions']

export const permissionSettingsSchema = z.object({
    allowGuestAccounts: z.boolean(),
})

const getPermissionSettings = async (): Promise<PermissionSettings> =>
    (await apiFetch<DataResponse<PermissionSettings>>(permissionShowRoute()))
        .data

export const permissionSettingsQuery = () =>
    queryOptions({
        queryKey: [...settingsQueries.all(), 'permissions'] as const,
        queryFn: getPermissionSettings,
    })

export const usePermissionSettings = () => useQuery(permissionSettingsQuery())

export const updatePermissionSettings = async (
    payload: z.infer<typeof permissionSettingsSchema>
): Promise<PermissionSettings> =>
    (
        await apiFetch<DataResponse<PermissionSettings>>(
            permissionUpdateRoute(),
            { body: { allow_guest_accounts: payload.allowGuestAccounts } }
        )
    ).data

// --- Telemetry --------------------------------------------------------------

export type TelemetrySettings = App.Data.Admin.Settings.TelemetrySettingsData

/** The report as JSON. Its shape is the console's contract (docs/telemetry.md), not a panel type. */
export type TelemetryReport = Record<string, unknown>

const telemetryShowRoute =
    TelemetrySettingsController.show['/api/admin/settings/telemetry']
const telemetryUpdateRoute =
    TelemetrySettingsController.update['/api/admin/settings/telemetry']
const telemetryReportRoute =
    TelemetrySettingsController.report['/api/admin/settings/telemetry/report']

export const telemetrySettingsSchema = z.object({
    enabled: z.boolean(),
})

const getTelemetrySettings = async (): Promise<TelemetrySettings> =>
    (await apiFetch<DataResponse<TelemetrySettings>>(telemetryShowRoute())).data

export const telemetrySettingsQuery = () =>
    queryOptions({
        queryKey: [...settingsQueries.all(), 'telemetry'] as const,
        queryFn: getTelemetrySettings,
    })

export const useTelemetrySettings = () => useQuery(telemetrySettingsQuery())

export const updateTelemetrySettings = async (
    payload: z.infer<typeof telemetrySettingsSchema>
): Promise<TelemetrySettings> =>
    (
        await apiFetch<DataResponse<TelemetrySettings>>(
            telemetryUpdateRoute(),
            {
                body: { enabled: payload.enabled },
            }
        )
    ).data

const getTelemetryReport = async (): Promise<TelemetryReport> =>
    (
        await apiFetch<DataResponse<TelemetryReport>>(telemetryReportRoute(), {
            keepNames: true,
        })
    ).data

/** Built fresh on every open, so it always matches what would be sent at that moment. */
export const telemetryReportQuery = () =>
    queryOptions({
        queryKey: [...settingsQueries.all(), 'telemetry', 'report'] as const,
        queryFn: getTelemetryReport,
        staleTime: 0,
        gcTime: 0,
    })

export const useTelemetryReport = (enabled: boolean) =>
    useQuery({ ...telemetryReportQuery(), enabled })
