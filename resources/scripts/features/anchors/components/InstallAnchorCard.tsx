import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconExternalLink } from '@tabler/icons-react'

import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'

const INSTALL_DOCS_URL =
    'https://github.com/ConvoyPanel/panel/blob/main/docs/deployment.md#install-anchor-on-a-node'

/*
 * The same commands as docs/deployment.md. `testing` is the suite with the
 * prereleases, and `stable` is empty until Anchor has a stable release. The
 * lines aren't chained: `apt update` exits non-zero on a Proxmox host whose
 * enterprise repository has no subscription, and Anchor still installs.
 */
const INSTALL_COMMANDS = `install -d -m 0755 /etc/apt/keyrings
curl -fsSL https://apt.convoypanel.com/convoy.asc -o /etc/apt/keyrings/convoy.asc
cat >/etc/apt/sources.list.d/convoy.sources <<'EOF'
Types: deb
URIs: https://apt.convoypanel.com
Suites: testing
Components: main
Signed-By: /etc/apt/keyrings/convoy.asc
EOF
apt update
apt install -y anchor`

/**
 * Installs Anchor from Convoy's apt repository, or updates it. Shown above the
 * enrollment command, which needs Anchor on the host.
 */
const InstallAnchorCard = () => {
    const { t } = useLingui()

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Install or update Anchor</Trans>
                </CardTitle>
                <CardAction>
                    <a
                        href={INSTALL_DOCS_URL}
                        target={'_blank'}
                        rel={'noreferrer'}
                        className={
                            'hover:text-foreground inline-flex items-center gap-1 underline underline-offset-4'
                        }
                    >
                        <Trans>Installation docs</Trans>
                        <IconExternalLink className={'size-3.5'} />
                    </a>
                </CardAction>
            </CardHeader>
            <CardContent variant={'field'}>
                <CommandBlock
                    command={INSTALL_COMMANDS}
                    label={t`install commands`}
                />
            </CardContent>
        </Card>
    )
}

export default InstallAnchorCard
