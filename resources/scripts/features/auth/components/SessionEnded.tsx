import { currentUserQueries, getUser } from '@/features/auth/api.ts'
import { AuthenticatedUser } from '@/types/user.ts'
import { Trans } from '@lingui/react/macro'
import { useRouter } from '@tanstack/react-router'
import { AxiosError } from 'axios'
import { useCallback, useEffect, useRef, useState } from 'react'

import { leaveTo } from '@/lib/overlay-back.ts'
import { queryClient } from '@/lib/query-client.ts'
import { onSessionDoubt } from '@/lib/session-check.ts'
import { hasTypedText, watchTypedText } from '@/lib/typed-text.ts'

import {
    AlertDialog,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/AlertDialog'
import { Button, buttonVariants } from '@/components/ui/Button'

/** Who is signed in, or `null` for nobody. Throws when the panel can't say. */
const whoIsSignedIn = async (): Promise<AuthenticatedUser | null> => {
    try {
        return await getUser()
    } catch (e) {
        const status = (e as AxiosError).response?.status
        if (status === 401 || status === 403) return null

        throw e
    }
}

/**
 * Notices that the sign-in has ended: signed out in another tab, revoked on
 * another device, expired. The person goes to the sign-in page and comes back
 * to the same page from there. With text in a form they'd lose it that way, so
 * they're asked to sign in in another tab instead.
 */
const SessionEnded = () => {
    const router = useRouter()
    const [isAsking, setIsAsking] = useState(false)
    const isChecking = useRef(false)

    const leave = useCallback(async () => {
        const { href } = router.latestLocation

        // The sign-in page sends a signed-in visitor away, and asks this cache
        // first.
        queryClient.removeQueries({ queryKey: currentUserQueries.all() })
        await router.navigate({
            to: '/auth/login',
            search: { redirect: href === '/' ? undefined : href, ended: true },
            ignoreBlocker: true,
        })
        // The next person to sign in here may be someone else.
        queryClient.clear()
    }, [router])

    useEffect(() => watchTypedText(), [])

    useEffect(() => {
        if (isAsking) return

        return onSessionDoubt(() => {
            // The menu's Sign out clears the user itself, and leaves too.
            const isKnown = () =>
                queryClient.getQueryData(currentUserQueries.all()) !== undefined
            if (isChecking.current || !isKnown()) return
            isChecking.current = true

            void whoIsSignedIn()
                .then(async user => {
                    if (user || !isKnown()) return
                    if (hasTypedText()) return setIsAsking(true)

                    await leave()
                })
                .catch(() => {})
                .finally(() => {
                    isChecking.current = false
                })
        })
    }, [isAsking, leave])

    useEffect(() => {
        if (!isAsking) return

        const known = queryClient.getQueryData<AuthenticatedUser>(
            currentUserQueries.all()
        )
        const check = async () => {
            if (document.visibilityState !== 'visible') return

            const user = await whoIsSignedIn().catch(() => null)
            if (!user) return
            // Someone else signed in: nothing on this page is theirs.
            if (known && user.id !== known.id) {
                void leaveTo('/')

                return
            }

            setIsAsking(false)
            await queryClient.invalidateQueries()
        }

        window.addEventListener('focus', check)
        document.addEventListener('visibilitychange', check)

        return () => {
            window.removeEventListener('focus', check)
            document.removeEventListener('visibilitychange', check)
        }
    }, [isAsking])

    return (
        <AlertDialog open={isAsking}>
            <AlertDialogContent onEscapeKeyDown={e => e.preventDefault()}>
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        <Trans>You&apos;ve been signed out</Trans>
                    </AlertDialogTitle>
                    <AlertDialogDescription>
                        <Trans>
                            Sign in again in a new tab, then come back here. The
                            text you typed stays on this page.
                        </Trans>
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <Button
                        variant={'ghost'}
                        onClick={() => {
                            setIsAsking(false)
                            void leave()
                        }}
                    >
                        <Trans>Leave this page</Trans>
                    </Button>
                    <a
                        href={'/auth/login'}
                        target={'_blank'}
                        rel={'noopener'}
                        className={buttonVariants()}
                    >
                        <Trans>Sign in</Trans>
                    </a>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    )
}

export default SessionEnded
