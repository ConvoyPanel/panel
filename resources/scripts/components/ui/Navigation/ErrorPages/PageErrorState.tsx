import { Trans, useLingui } from '@lingui/react/macro'
import { useCallback, useEffect, useRef, useState } from 'react'

import { claimReload, isPanelReachable } from '@/lib/page-chunks.ts'

import { Button } from '@/components/ui/Button'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'

interface UnreachableProps {
    onRetry: () => void | Promise<void>
}

/**
 * The panel didn't answer. It sits in the page's column, so a sidebar that is
 * already there stays, and it tries again by itself once the browser is back
 * online.
 */
export const UnreachableState = ({ onRetry }: UnreachableProps) => {
    const { t } = useLingui()
    const [offline, setOffline] = useState(!navigator.onLine)
    const [isRetrying, setIsRetrying] = useState(false)

    const retry = useCallback(async () => {
        setIsRetrying(true)
        await onRetry()
        setIsRetrying(false)
    }, [onRetry])

    useEffect(() => {
        const onOnline = () => {
            setOffline(false)
            void retry()
        }
        const onOffline = () => setOffline(true)

        window.addEventListener('online', onOnline)
        window.addEventListener('offline', onOffline)

        return () => {
            window.removeEventListener('online', onOnline)
            window.removeEventListener('offline', onOffline)
        }
    }, [retry])

    return (
        <SimpleEmptyState
            page
            role={'alert'}
            illustration={'alert'}
            title={offline ? t`You’re offline` : t`Couldn’t reach the panel`}
            description={
                offline
                    ? t`This page opens once you’re connected again.`
                    : t`Check your connection, then try again.`
            }
            action={
                <Button
                    variant={'outline'}
                    loading={isRetrying}
                    onClick={() => void retry()}
                >
                    <Trans>Try again</Trans>
                </Button>
            }
        />
    )
}

/**
 * A page whose own files didn't load. After an upgrade they have new names, so
 * it reloads the tab at this address once. Without a connection a reload would
 * trade the panel for the browser's error page, so it asks the panel first.
 */
export const MissingPageState = () => {
    const { t } = useLingui()
    const [state, setState] = useState<'checking' | 'unreachable' | 'failed'>(
        'checking'
    )
    const checked = useRef(false)

    useEffect(() => {
        // StrictMode runs effects twice, and the first run claims the reload.
        if (checked.current) return
        checked.current = true

        void isPanelReachable().then(reachable => {
            if (!reachable) return setState('unreachable')
            if (!claimReload()) return setState('failed')

            window.location.reload()
        })
    }, [])

    const retry = useCallback(async () => {
        if (await isPanelReachable()) window.location.reload()
    }, [])

    if (state === 'checking') return null

    if (state === 'unreachable') return <UnreachableState onRetry={retry} />

    return (
        <SimpleEmptyState
            page
            role={'alert'}
            illustration={'alert'}
            title={t`Couldn’t load this page`}
            description={t`Try again in a moment.`}
            action={
                <Button
                    variant={'outline'}
                    onClick={() => window.location.reload()}
                >
                    <Trans>Try again</Trans>
                </Button>
            }
        />
    )
}
