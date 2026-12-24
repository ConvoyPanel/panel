import { BYTES_PER_MB } from '@/features/bandwidth/overage-penalty.ts'
import type { Server } from '@/types/server'
import { formatAmount } from '@/utils/format.ts'
import { i18n } from '@lingui/core'
import { t } from '@lingui/core/macro'

import { USAGE_FULL, USAGE_NEAR } from '@/components/ui/Progress'

/** Of its limit, in percent. Null when it has no limit. */
export const bandwidthPercent = (usage: number, limit: number) => {
    if (limit < 0) return null

    return limit === 0 ? USAGE_FULL : (usage / limit) * 100
}

/** Which step the usage is in, the same ones the owner is emailed about. */
export const bandwidthStep = (usage: number, limit: number) => {
    const percent = bandwidthPercent(usage, limit)

    if (percent === null || percent < USAGE_NEAR) return null

    return percent >= USAGE_FULL ? 'reached' : 'near'
}

/** "January 23". The reset is a day of the panel's calendar, not the reader's. */
const formatReset = (resetsAt: string) =>
    new Intl.DateTimeFormat(i18n.locale, {
        month: 'long',
        day: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${resetsAt.slice(0, 10)}T00:00:00Z`))

/** A server's bandwidth this month, in the words every screen uses. */
export const monthlyBandwidth = ({ bandwidth }: Pick<Server, 'bandwidth'>) => {
    const { usage, limit, resetsAt, effectivePenalty } = bandwidth
    const percent = bandwidthPercent(usage, limit)
    const date = formatReset(resetsAt)
    const isReached = percent !== null && percent >= USAGE_FULL
    const isCut = effectivePenalty.action === 'disconnect'
    const rate = `${i18n.number((effectivePenalty.rate ?? 0) / BYTES_PER_MB)}\u00a0MB/s`
    const total = formatAmount(Math.max(0, limit))
    const difference = formatAmount(Math.abs(limit - usage))

    return {
        percent: percent ?? undefined,
        isReached,
        used: formatAmount(usage),
        of: percent === null ? t`this month` : t`of ${total} this month`,
        rest:
            percent === null
                ? t`Unmetered`
                : isReached
                  ? t`${difference} over`
                  : t`${difference} left`,
        resets: t`Starts over ${date}`,
        /** What the limit does, or is doing. */
        penalty:
            percent === null
                ? null
                : isCut
                  ? isReached
                      ? t`Disconnected until then`
                      : t`Disconnects at the limit`
                  : isReached
                    ? t`Slowed to ${rate} until then`
                    : t`Slows to ${rate} at the limit`,
        /** The line on every page of a server that has used it up. */
        notice:
            !isReached || limit === 0
                ? null
                : isCut
                  ? t`This server used its ${total}. It's disconnected from the network until ${date}.`
                  : t`This server used its ${total}. It runs at ${rate} until ${date}.`,
    }
}

/** What the server may use, for its specifications. */
export const bandwidthAllowance = (limit: number) => {
    const total = formatAmount(Math.max(0, limit))

    return limit < 0 ? t`Unmetered` : t`${total} per month`
}
