import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import { Trans } from '@lingui/react/macro'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

const RESTORE_DOCS_URL =
    'https://github.com/ConvoyPanel/panel/blob/main/docs/deployment.md#restoring-a-backup'

type PanelTlsMode = App.Enums.Anchor.PanelTlsMode
type PanelKeyStatus = App.Enums.Anchor.PanelKeyStatus

export interface PanelLinkProps {
    /** Where Anchor runs, for the wording: a node, or a relay's host. */
    kind: 'node' | 'relay'
    /** Named in each title. Left out on the page of the installation itself. */
    name?: string
    tlsMode: PanelTlsMode | null
    keyStatus: PanelKeyStatus | null
    /** `anchor pin-panel-key …`, sent when the key isn't pinned or is retired. */
    pinCommand: string | null
    /** The bundled relay reaches the panel over HTTP inside the stack, which is expected. */
    bundled?: boolean
}

/**
 * What is wrong with how Anchor on a node or relay trusts the panel:
 * verification turned off, plain HTTP, or a retired panel key. What only needs
 * a look is in `PanelLinkNotices`.
 */
const PanelLinkAlerts = ({
    kind,
    name,
    tlsMode,
    keyStatus,
    pinCommand,
    bundled = false,
}: PanelLinkProps) => (
    <>
        {tlsMode === 'off' && (
            <Alert variant={'destructive'}>
                <AlertTitle>
                    {name ? (
                        <Trans>
                            Anchor on <bdi>{name}</bdi> doesn’t verify the
                            panel’s certificate
                        </Trans>
                    ) : (
                        <Trans>
                            Anchor doesn’t verify the panel’s certificate
                        </Trans>
                    )}
                </AlertTitle>
                <AlertDescription>
                    {kind === 'node' ? (
                        <Trans>
                            Verification is off in this node’s anchor.toml, so
                            anyone on the network between the node and the panel
                            can read the enrollment token and the secret the
                            panel sends back. Set tls_verify = true in
                            /etc/anchor/anchor.toml, then restart Anchor.
                        </Trans>
                    ) : (
                        <Trans>
                            Verification is off in this relay’s anchor.toml, so
                            anyone on the network between the relay and the
                            panel can read the enrollment token and the secret
                            the panel sends back. Set tls_verify = true in
                            /etc/anchor/anchor.toml, then restart Anchor.
                        </Trans>
                    )}
                </AlertDescription>
            </Alert>
        )}

        {tlsMode === 'plain' && !bundled && (
            <Alert variant={'destructive'}>
                <AlertTitle>
                    {name ? (
                        <Trans>
                            Anchor on <bdi>{name}</bdi> connects to the panel
                            over HTTP
                        </Trans>
                    ) : (
                        <Trans>Anchor connects to the panel over HTTP</Trans>
                    )}
                </AlertTitle>
                <AlertDescription>
                    {kind === 'node' ? (
                        <Trans>
                            The enrollment token and Anchor’s secret cross the
                            network unencrypted. Set an https:// panel URL in
                            Settings → Anchor or on the Connectivity card.
                        </Trans>
                    ) : (
                        <Trans>
                            The enrollment token and Anchor’s secret cross the
                            network unencrypted. Set an https:// panel URL in
                            Settings → Anchor or on the relay.
                        </Trans>
                    )}
                </AlertDescription>
            </Alert>
        )}

        {keyStatus === 'retired' && pinCommand && (
            <Alert variant={'destructive'}>
                <AlertTitle>
                    {name ? (
                        <Trans>
                            Anchor on <bdi>{name}</bdi> pinned a retired panel
                            key
                        </Trans>
                    ) : (
                        <Trans>Anchor pinned a retired panel key</Trans>
                    )}
                </AlertTitle>
                <AlertDescription className={'space-y-2'}>
                    <p>
                        {bundled ? (
                            <Trans>
                                It refuses the panel’s replies, so it gets no
                                new settings. Run this on the panel’s host as
                                root:
                            </Trans>
                        ) : kind === 'node' ? (
                            <Trans>
                                It refuses the panel’s replies, so it gets no
                                new settings. Run this on the node as root:
                            </Trans>
                        ) : (
                            <Trans>
                                It refuses the panel’s replies, so it gets no
                                new settings. Run this on the relay’s host as
                                root:
                            </Trans>
                        )}
                    </p>
                    <CommandBlock command={pinCommand} />
                    <p>
                        <Trans>
                            If this panel was restored from a backup, put its
                            key file back instead. See{' '}
                            <a
                                href={RESTORE_DOCS_URL}
                                target={'_blank'}
                                rel={'noreferrer'}
                            >
                                Restoring a backup
                            </a>
                            .
                        </Trans>
                    </p>
                </AlertDescription>
            </Alert>
        )}
    </>
)

export default PanelLinkAlerts
