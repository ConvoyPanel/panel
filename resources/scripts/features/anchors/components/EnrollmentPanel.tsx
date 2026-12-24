import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import type { AnchorEnrollment } from '@/features/anchors/types.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { ReactNode, useEffect, useRef, useState } from 'react'

import { Alert, AlertAction, AlertTitle } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { CardContent, CardFooter } from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { StatusDot } from '@/components/ui/Status'

interface Props {
    /** Shown after "Enrolled" once it arrives, when the build is known. */
    version?: string | null
    /**
     * Mints the token. Passed in rather than chosen here, because the same
     * panel serves three jobs that differ only in which endpoint issues:
     * enrolling a brand-new machine, installing an agent on a node carried over
     * from v4, and re-keying a relay.
     */
    issueToken: () => Promise<
        Pick<AnchorEnrollment, 'command' | 'expiresAt' | 'checkPanelKey'>
    >
    /** Something has arrived, so stop polling and stop offering the command. */
    done: boolean
    /** Said beside the countdown: "Waiting for the node". */
    waiting?: ReactNode
    /** The caller found out that the command no longer works, before its time is up. */
    ended?: boolean
    /** A stable id for what this panel is issuing for; re-issues when it changes. */
    subject: number | string
    /** Invalidates whatever list is watching for the arrival. */
    refresh: () => Promise<unknown>
}

const format = (seconds: number) =>
    `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`

/**
 * Seconds left on the outstanding token. The command stops working when this
 * hits zero, and a command that quietly expires is indistinguishable from one
 * that never worked.
 */
const useCountdown = (expiresAt?: string) => {
    const [remaining, setRemaining] = useState<number | null>(null)

    useEffect(() => {
        if (!expiresAt) {
            setRemaining(null)

            return
        }

        const tick = () =>
            setRemaining(
                Math.max(
                    0,
                    Math.floor(
                        (new Date(expiresAt).getTime() - Date.now()) / 1000
                    )
                )
            )

        tick()
        const interval = setInterval(tick, 1000)

        return () => clearInterval(interval)
    }, [expiresAt])

    return remaining
}

/**
 * The command to run on the host and the wait for it to call home, as the
 * body of a tray: the command in the white card, its state in the tray's
 * footer (Enroll board). Put it straight inside a `Card`, under the tray's
 * title; it is used on the enroll page and in the relay dialog.
 *
 * The footer says what it is waiting for and counts down while the command is
 * good, and the arrival announces itself ("Enrolled", and on the Add node page
 * a card for the node).
 */
const EnrollmentPanel = ({
    version,
    issueToken,
    done,
    waiting,
    ended = false,
    subject,
    refresh,
}: Props) => {
    const { t } = useLingui()
    const issue = useMutation({ mutationFn: issueToken })
    const remaining = useCountdown(issue.data?.expiresAt)

    // Issuing a token is a write, so it happens once per open rather than on
    // every render. StrictMode's first mount is over before the timer fires: a
    // token issued in it would never reach the second one.
    const { mutate } = issue
    useEffect(() => {
        const timer = setTimeout(() => mutate())

        return () => clearTimeout(timer)
    }, [subject, mutate])

    /*
     * The list already polls every 30s, which is fine for a screen you glance
     * at and far too slow for a screen you are watching. While this is open and
     * nothing has enrolled yet, poll hard: the flip to "Enrolled" is the
     * payoff of the flow.
     *
     * `refresh` is read through a ref so a caller that rebuilds the callback
     * each render doesn't restart the interval every render.
     */
    const refreshRef = useRef(refresh)
    refreshRef.current = refresh
    useEffect(() => {
        if (done) return

        const interval = setInterval(() => void refreshRef.current(), 5_000)

        return () => clearInterval(interval)
    }, [done])

    const command = issue.data?.command
    const timeLeft = remaining === null ? null : format(remaining)

    return (
        <>
            <CardContent variant={'field'}>
                {issue.isPending && <Skeleton className={'h-9 w-full'} />}

                {issue.isError && (
                    <Alert variant={'destructive'}>
                        <AlertTitle className={'mb-0'}>
                            {getApiErrorMessage(
                                issue.error,
                                t`Couldn't create an install command.`
                            )}
                        </AlertTitle>
                        <AlertAction>
                            <Button
                                variant={'outline'}
                                size={'sm'}
                                onClick={() => issue.mutate()}
                            >
                                <Trans>Try again</Trans>
                            </Button>
                        </AlertAction>
                    </Alert>
                )}

                {command && (
                    // A read-only value field, not an input: the text is
                    // pasted once and never typed into.
                    <CommandBlock
                        command={command}
                        label={t`install command`}
                    />
                )}

                {/* The browser clicked through a certificate warning to get
                    here, so the page, and the key in it, could be someone
                    else's. The panel's host can say for sure. */}
                {command && issue.data?.checkPanelKey && (
                    <p className={'text-hint text-muted-foreground mt-2'}>
                        <Trans>
                            This page didn’t come over a CA-verified connection.
                            Before you run the command, check that its
                            --panel-key matches what{' '}
                            <code className={'font-mono'}>
                                convoy panel-key
                            </code>{' '}
                            prints on the panel’s host.
                        </Trans>
                    </p>
                )}
            </CardContent>

            {issue.data && (
                <CardFooter>
                    {done ? (
                        <span className={'flex items-center gap-1.5'}>
                            <StatusDot tone={'success'} strong>
                                <Trans>Enrolled</Trans>
                            </StatusDot>
                            {version && (
                                <span className={'tabular-nums'}>
                                    · {version}
                                </span>
                            )}
                        </span>
                    ) : remaining === null ? null : remaining > 0 && !ended ? (
                        <>
                            {waiting && <span>{waiting}</span>}
                            <span className={'tabular-nums'}>
                                <Trans>Expires in {timeLeft}</Trans>
                            </span>
                        </>
                    ) : (
                        <>
                            <span className={'text-danger-text font-medium'}>
                                <Trans>Expired</Trans>
                            </span>
                            <Button
                                variant={'outline'}
                                loading={issue.isPending}
                                onClick={() => issue.mutate()}
                            >
                                <Trans>New command</Trans>
                            </Button>
                        </>
                    )}
                </CardFooter>
            )}
        </>
    )
}

export default EnrollmentPanel
