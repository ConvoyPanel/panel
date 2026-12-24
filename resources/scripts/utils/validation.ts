import { t } from '@lingui/core/macro'
import { ZodString, z } from 'zod'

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
