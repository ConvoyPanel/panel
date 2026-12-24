import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { Trans } from '@lingui/react/macro'
import { Link, useLocation, useNavigate } from '@tanstack/react-router'
import { parseISO } from 'date-fns'

import { formatDayTime } from '@/lib/dates.ts'

import { Button } from '@/components/ui/Button'
import { NoticeLine } from '@/components/ui/Notice'

import { useNodeChangePause } from '../api.ts'
import ContinueButton from './ContinueButton.tsx'

const COMPARE = '/admin/servers/compare'

/** On every admin page while a restored panel leaves the nodes alone. */
const RestoreNotice = () => {
    const navigate = useNavigate()
    const canContinue = useAdminPermission('servers.manage')
    const { data: pause } = useNodeChangePause()
    const isComparing = useLocation({
        select: location => location.pathname.startsWith(COMPARE),
    })

    if (!pause?.isPaused) return null

    const time =
        pause.backupMadeAt && formatDayTime(parseISO(pause.backupMadeAt))

    return (
        <NoticeLine
            className={
                'justify-between max-sm:flex-col max-sm:items-start @xl:min-h-8'
            }
            action={
                <span className={'flex shrink-0 items-center gap-2'}>
                    {!isComparing && (
                        <Button variant={'outline'} size={'sm'} asChild>
                            <Link to={COMPARE}>
                                <Trans>Compare servers</Trans>
                            </Link>
                        </Button>
                    )}
                    {canContinue && (
                        <ContinueButton
                            pause={pause}
                            onContinued={() => {
                                if (isComparing) {
                                    void navigate({ to: '/admin/servers' })
                                }
                            }}
                        />
                    )}
                </span>
            }
        >
            {time ? (
                <Trans>
                    Restored from {time}. Changes to nodes are paused.
                </Trans>
            ) : (
                <Trans>
                    The panel was restored. Changes to nodes are paused.
                </Trans>
            )}
        </NoticeLine>
    )
}

export default RestoreNotice
