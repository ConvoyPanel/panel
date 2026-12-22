import { Trans, useLingui } from '@lingui/react/macro'
import { IconCircleCheck } from '@tabler/icons-react'

import { Badge } from '@/components/ui/Badge'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

/** Anything that reports a protocol range: a node's agent, a relay, a claim. */
interface ProtocolLike {
    protocolMin: number | null
    protocolMax: number | null
    panelProtocolVersion: number
    compatibility: App.Enums.Anchor.AnchorCompatibility | null
}

const range = (anchor: ProtocolLike) =>
    anchor.protocolMin === anchor.protocolMax
        ? `${anchor.protocolMin}`
        : `${anchor.protocolMin}–${anchor.protocolMax}`

/**
 * Whether this build can talk to this panel, as a state rather than a sum the
 * reader has to do. "2–3 · panel speaks 1" made every healthy anchor carry the
 * arithmetic for the rare broken one; the numbers are still there, but only
 * where they explain something -- under the marker, on hover.
 *
 * The trigger is a real focusable element rather than `asChild` over a span, so
 * the explanation is reachable by keyboard (same as NodeStatusIndicator and the
 * admin nodes card).
 */
const AnchorProtocol = ({
    anchor,
    quiet,
}: {
    anchor: ProtocolLike
    /**
     * Roster mode: show the badge when something is wrong and nothing at all
     * when it isn't. A green tick on every healthy row would be colour spent on
     * the answer "as expected", which is the opposite of what the list is for.
     */
    quiet?: boolean
}) => {
    const { t } = useLingui()
    if (quiet && anchor.compatibility !== 'incompatible') return null

    if (anchor.protocolMin === null || anchor.protocolMax === null) {
        return (
            <TooltipProvider>
                <Tooltip>
                    <TooltipTrigger className='text-muted-foreground cursor-help text-sm'>
                        <Trans>Not reported</Trans>
                    </TooltipTrigger>
                    <TooltipContent className='max-w-64'>
                        <Trans>
                            This anchor hasn&apos;t told the panel which
                            protocol versions it speaks. It reports that on its
                            first heartbeat after enrolling.
                        </Trans>
                    </TooltipContent>
                </Tooltip>
            </TooltipProvider>
        )
    }

    const protocol = range(anchor)
    const panelProtocol = anchor.panelProtocolVersion

    if (anchor.compatibility === 'incompatible') {
        return (
            <TooltipProvider>
                <Tooltip>
                    <TooltipTrigger className='cursor-help'>
                        <Badge variant='destructive'>
                            <Trans>Incompatible</Trans>
                        </Badge>
                    </TooltipTrigger>
                    <TooltipContent className='max-w-64'>
                        <Trans>
                            Speaks protocol {protocol}, and this panel speaks{' '}
                            {panelProtocol}. Console sessions will fail until
                            the two overlap. Upgrade whichever side is behind.
                        </Trans>
                    </TooltipContent>
                </Tooltip>
            </TooltipProvider>
        )
    }

    return (
        <TooltipProvider>
            <Tooltip>
                <TooltipTrigger
                    className='text-success flex cursor-help items-center gap-1.5 text-sm'
                    aria-label={t`Compatible with this panel`}
                >
                    <IconCircleCheck className='size-4' aria-hidden />
                    <Trans>Compatible</Trans>
                </TooltipTrigger>
                <TooltipContent className='max-w-64'>
                    <Trans>
                        Speaks protocol {protocol}, which this panel supports.
                    </Trans>
                </TooltipContent>
            </Tooltip>
        </TooltipProvider>
    )
}

export default AnchorProtocol
