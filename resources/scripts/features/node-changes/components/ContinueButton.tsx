import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { parseISO } from 'date-fns'
import { useState } from 'react'

import { formatDayTime } from '@/lib/dates.ts'
import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

import {
    type NodeChangePause,
    nodeChangeQueries,
    useResumeNodeChanges,
} from '../api.ts'

interface Props {
    pause: NodeChangePause
    onContinued?: () => void
}

/** Ends the pause, after saying what happens then. */
const ContinueButton = ({ pause, onContinued }: Props) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const resume = useResumeNodeChanges()
    const [isReading, setIsReading] = useState(false)

    const onClick = async () => {
        setIsReading(true)
        // Without an answer the question is asked without the numbers.
        const comparison = await queryClient
            .fetchQuery(nodeChangeQueries.comparison())
            .catch(() => null)
        setIsReading(false)

        const time =
            pause.backupMadeAt && formatDayTime(parseISO(pause.backupMadeAt))
        const stopped =
            comparison?.changing.filter(server => server.change === 'stop')
                .length ?? 0
        const open =
            (comparison?.missing.length ?? 0) +
            (comparison?.unmanaged.length ?? 0) +
            (comparison?.changing.filter(server => server.guestLocations.length)
                .length ?? 0)

        const confirmed = await confirm({
            title: t`Let Convoy change the nodes again?`,
            description: [
                time
                    ? t`Backup schedules, port forwards and firewall policies run again, with the data from ${time}.`
                    : t`Backup schedules, port forwards and firewall policies run again, with the restored data.`,
                stopped > 0 &&
                    t`${plural(stopped, {
                        one: '# suspended server is stopped.',
                        other: '# suspended servers are stopped.',
                    })}`,
                open > 0 &&
                    t`${plural(open, {
                        one: '# difference is still open.',
                        other: '# differences are still open.',
                    })}`,
            ]
                .filter(Boolean)
                .join(' '),
            confirmText: t`Continue`,
            action: () => resume.mutateAsync(),
            actionError: t`Couldn't end the pause`,
        })
        if (!confirmed) return

        toast.add({
            title: t`Convoy changes the nodes again`,
            type: 'success',
        })
        onContinued?.()
    }

    return (
        <Button size={'sm'} loading={isReading} onClick={() => void onClick()}>
            <Trans>Continue</Trans>
        </Button>
    )
}

export default ContinueButton
