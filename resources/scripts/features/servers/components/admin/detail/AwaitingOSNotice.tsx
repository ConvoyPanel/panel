import { useUser as useViewer } from '@/features/auth/api.ts'
import { useUser } from '@/features/users/api.ts'
import useClipboard from '@/hooks/use-clipboard.ts'
import type { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'

/**
 * A server created without a system. The owner's page has the form to choose
 * one, so this has its link to send, and opens it for an administrator who may
 * use the server.
 */
const AwaitingOSNotice = ({ server }: { server: Server }) => {
    const { t } = useLingui()
    const { data: viewer } = useViewer()
    const { data: owner } = useUser(server.userId)
    const { copy, copied } = useClipboard({ timeout: 1400 })
    const ownerName = owner && isolate(owner.name)

    return (
        <Alert>
            <AlertTitle>
                {ownerName
                    ? t`Waiting for ${ownerName} to choose an operating system`
                    : t`Waiting for the owner to choose an operating system`}
            </AlertTitle>
            <AlertDescription>
                <Trans>
                    The VM is created when they do. They choose it on the
                    server's page.
                </Trans>
            </AlertDescription>
            <AlertAction className={'flex flex-wrap gap-2'}>
                <Button
                    variant={'outline'}
                    size={'sm'}
                    onClick={() =>
                        copy(`${window.location.origin}/servers/${server.uuid}`)
                    }
                >
                    {copied ? t`Copied` : t`Copy link`}
                </Button>
                {viewer?.adminPermissions?.includes('servers.manage') && (
                    <Button variant={'outline'} size={'sm'} asChild>
                        <Link
                            to={'/servers/$serverUuid'}
                            params={{ serverUuid: server.uuid }}
                        >
                            <Trans>Install one now</Trans>
                        </Link>
                    </Button>
                )}
            </AlertAction>
        </Alert>
    )
}

export default AwaitingOSNotice
