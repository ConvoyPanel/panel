import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import type { PanelLinkProps } from '@/features/anchors/components/PanelLinkAlerts.tsx'
import { Trans } from '@lingui/react/macro'

import { NoticeLine } from '@/components/ui/Notice'

/**
 * How Anchor on a node or relay trusts the panel, where that works but could be
 * better: a certificate no CA vouches for, or a panel key that isn't pinned.
 * Lines for a `NoticeList`. What is broken is in `PanelLinkAlerts`.
 */
const PanelLinkNotices = ({
    kind,
    name,
    tlsMode,
    keyStatus,
    pinCommand,
    bundled = false,
}: PanelLinkProps) => (
    <>
        {tlsMode === 'pinned' && (
            <NoticeLine>
                {name ? (
                    <Trans>
                        Anchor on <bdi>{name}</bdi> trusts the panel’s
                        certificate only because the panel key vouches for it.
                        To clear this, move the panel to a domain name.
                    </Trans>
                ) : (
                    <Trans>
                        Anchor trusts the panel’s certificate only because the
                        panel key vouches for it. To clear this, move the panel
                        to a domain name.
                    </Trans>
                )}
            </NoticeLine>
        )}

        {keyStatus === 'none' && pinCommand && (
            <div className={'flex min-w-0 flex-col gap-2'}>
                <NoticeLine>
                    {name ? (
                        <Trans>
                            Anchor on <bdi>{name}</bdi> doesn’t check that
                            replies come from this panel.
                        </Trans>
                    ) : (
                        <Trans>
                            Anchor doesn’t check that replies come from this
                            panel.
                        </Trans>
                    )}{' '}
                    {bundled ? (
                        <Trans>
                            Update Anchor to 0.1.0-alpha.4 or later, then run
                            this on the panel’s host as root:
                        </Trans>
                    ) : kind === 'node' ? (
                        <Trans>
                            Update Anchor to 0.1.0-alpha.4 or later, then run
                            this on the node as root:
                        </Trans>
                    ) : (
                        <Trans>
                            Update Anchor to 0.1.0-alpha.4 or later, then run
                            this on the relay’s host as root:
                        </Trans>
                    )}
                </NoticeLine>
                <CommandBlock command={pinCommand} />
            </div>
        )}
    </>
)

export default PanelLinkNotices
