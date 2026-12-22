import { t } from '@lingui/core/macro'
import { formatDistanceToNowStrict } from 'date-fns'

export type AnchorTone = 'online' | 'waiting' | 'down'

export interface AnchorStatus {
    tone: AnchorTone
    label: string
    /**
     * The line under the label. Every state has one: for a healthy installation
     * it is provenance, and for every other state it is the diagnosis, which is
     * why "last seen" lives here rather than in a column of its own -- next to
     * "Online" it says nothing, and next to "Unreachable" it is the whole story.
     */
    detail: string
}

const relative = (value: string) =>
    formatDistanceToNowStrict(new Date(value), { addSuffix: true })

/**
 * Reads any Anchor installation: a node's agent, a relay, or a machine still
 * waiting in the queue. They answer the same question, so they get the same
 * vocabulary.
 */
export interface AnchorLike {
    compatibility: App.Enums.Anchor.AnchorCompatibility | null
    lastSeenAt: string | null
}

const anchorStatus = (anchor: AnchorLike): AnchorStatus => {
    const when = anchor.lastSeenAt ? relative(anchor.lastSeenAt) : null
    const lastSeen = when ? t`Last seen ${when}` : t`Has never reported in`

    switch (anchor.compatibility) {
        case 'compatible':
            return { tone: 'online', label: t`Online`, detail: lastSeen }
        case 'offline':
            return { tone: 'down', label: t`Unreachable`, detail: lastSeen }
        // The version numbers that explain this live under the Protocol marker
        // (AnchorProtocol), where they are one hover away instead of asking
        // every reader to compare two ranges in passing.
        case 'incompatible':
            return {
                tone: 'down',
                label: t`Version mismatch`,
                detail: lastSeen,
            }
        case 'unenrolled':
            return {
                tone: 'waiting',
                label: t`Waiting for install`,
                detail: t`No agent has enrolled on this host yet`,
            }
        default:
            // Null: a node with no agent installed. The v4 shape, and not a
            // fault -- everything except the console works without one.
            return {
                tone: 'waiting',
                label: t`No agent`,
                detail: t`Console and template installs are unavailable`,
            }
    }
}

export default anchorStatus
