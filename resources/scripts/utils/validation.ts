import { t } from '@lingui/core/macro'
import { ZodString, z } from 'zod'

/**
 * Mirrors App\Rules\Password: the one rule for a server's password, whether it
 * is set with a new server, a rebuild or a change. The guest's own policy is what
 * it exists to satisfy, unlike an account's password (utils/password.ts).
 */
export const isServerPassword = (password: string) =>
    /^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])(?=.*[^A-Za-z0-9\s]).{8,}$/s.test(
        password
    )

export const serverPassword = () =>
    z
        .string()
        .max(191, { error: () => t`Must be at most 191 characters` })
        .refine(isServerPassword, {
            error: () =>
                t`Must be at least 8 characters, with an uppercase letter, a lowercase letter, a number and a symbol`,
        })
        // Typed at the server's console too, which has a US layout.
        .refine(password => /^[\x20-\x7E]*$/.test(password), {
            error: () => t`Must use only characters on a US keyboard`,
        })

const ipAddress = z.union([z.ipv4(), z.ipv6()])

export const isIpAddress = (value: string): boolean =>
    ipAddress.safeParse(value).success

export const hostname = (string?: ZodString) =>
    (string ?? z.string()).regex(
        /^(([a-zA-Z0-9]|[a-zA-Z0-9][a-zA-Z0-9\-]*[a-zA-Z0-9])\.)*([A-Za-z0-9]|[A-Za-z0-9][A-Za-z0-9\-]*[A-Za-z0-9])$/,
        {
            error: () =>
                t`Use letters, digits, hyphens and dots, like web1.example.com`,
        }
    )
