import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

type PanelTlsMode = App.Enums.Anchor.PanelTlsMode
type PanelKeyStatus = App.Enums.Anchor.PanelKeyStatus

interface Props {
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

const on = (name: string | undefined) => (name ? ` on ${name}` : '')

/**
 * What is wrong with how Anchor on a node or relay trusts the panel: a
 * certificate no CA vouches for, verification turned off, plain HTTP, or a
 * panel key that isn't pinned or has been retired.
 */
const PanelLinkNotices = ({
    kind,
    name,
    tlsMode,
    keyStatus,
    pinCommand,
    bundled = false,
}: Props) => {
    const host = bundled
        ? 'the panel’s host'
        : kind === 'node'
          ? 'the node'
          : 'the relay’s host'
    const config =
        kind === 'node' ? 'this node’s anchor.toml' : 'this relay’s anchor.toml'

    return (
        <>
            {tlsMode === 'pinned' && (
                <Alert variant={'warning'}>
                    <AlertTitle>
                        Panel certificate not CA-verified{on(name)}
                    </AlertTitle>
                    <AlertDescription>
                        No certificate authority issued the panel’s certificate
                        for the address Anchor uses. Anchor accepts it because
                        the panel key vouches for it. To clear this, move the
                        panel to a domain name.
                    </AlertDescription>
                </Alert>
            )}

            {tlsMode === 'off' && (
                <Alert variant={'destructive'}>
                    <AlertTitle>
                        Anchor{on(name)} doesn’t verify the panel’s certificate
                    </AlertTitle>
                    <AlertDescription>
                        Verification is off in {config}, so anyone on the
                        network between{' '}
                        {kind === 'node' ? 'the node' : 'the relay'} and the
                        panel can read the enrollment token and the secret the
                        panel sends back. Set tls_verify = true in
                        /etc/anchor/anchor.toml, then restart Anchor.
                    </AlertDescription>
                </Alert>
            )}

            {tlsMode === 'plain' && !bundled && (
                <Alert variant={'destructive'}>
                    <AlertTitle>
                        Anchor{on(name)} connects to the panel over HTTP
                    </AlertTitle>
                    <AlertDescription>
                        The enrollment token and Anchor’s secret cross the
                        network unencrypted. Set an https:// panel URL in
                        Settings → Anchor
                        {kind === 'node'
                            ? ' or on the Connectivity card.'
                            : ' or on the relay.'}
                    </AlertDescription>
                </Alert>
            )}

            {keyStatus === 'none' && pinCommand && (
                <Alert variant={'warning'}>
                    <AlertTitle>Panel key not pinned{on(name)}</AlertTitle>
                    <AlertDescription className={'space-y-2'}>
                        <p>
                            Anchor doesn’t check that replies come from this
                            panel. Update Anchor to 0.1.0-alpha.4 or later, then
                            run this on {host} as root:
                        </p>
                        <CommandBlock command={pinCommand} />
                    </AlertDescription>
                </Alert>
            )}

            {keyStatus === 'retired' && pinCommand && (
                <Alert variant={'destructive'}>
                    <AlertTitle>
                        Anchor{on(name)} pinned a retired panel key
                    </AlertTitle>
                    <AlertDescription className={'space-y-2'}>
                        <p>
                            It refuses the panel’s replies, so it gets no new
                            settings. Run this on {host} as root:
                        </p>
                        <CommandBlock command={pinCommand} />
                    </AlertDescription>
                </Alert>
            )}
        </>
    )
}

export default PanelLinkNotices
