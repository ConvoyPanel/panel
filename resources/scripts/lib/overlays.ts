import { useLayoutEffect, useState, useSyncExternalStore } from 'react'

import { rememberFocus, returnFocus } from '@/lib/return-focus.ts'

/*
 * Which dialogs, sheets, menus, popovers and selects are on screen.
 *
 * A view transition paints every element it names above the snapshot that holds
 * the rest of the page, so rows or a page that animate while one of these is up
 * are drawn over it. Whatever starts a transition asks here first.
 *
 * Every popup registers itself for as long as it is mounted, which includes its
 * exit animation (`OverlayPresence`).
 */

/** `closing` while everything still on screen is animating out. */
export type OverlayState = 'none' | 'open' | 'closing'

const overlays = new Map<symbol, boolean>()
const listeners = new Set<() => void>()

export const overlayState = (): OverlayState => {
    if (overlays.size === 0) return 'none'

    return [...overlays.values()].includes(true) ? 'open' : 'closing'
}

const changed = () => listeners.forEach(listener => listener())

/**
 * A form refetches its list and closes right after, so an open dialog gets
 * about two frames to start closing.
 */
const ABOUT_TO_CLOSE_MS = 32

/** Longer than any exit animation, for a popup that never reports its end. */
const LIMIT_MS = 600

/**
 * Resolves once nothing covers the page: `true` when the last popup is gone,
 * `false` when one stays open, such as a filter menu or a dialog that keeps
 * its place after saving.
 */
export const overlaysClosed = async (): Promise<boolean> => {
    if (overlayState() === 'open') {
        await new Promise(resolve => setTimeout(resolve, ABOUT_TO_CLOSE_MS))
    }

    if (overlayState() !== 'closing') return overlayState() === 'none'

    return new Promise(resolve => {
        const finish = () => {
            clearTimeout(timer)
            listeners.delete(check)
            resolve(overlayState() !== 'open')
        }
        const check = () => {
            if (overlayState() !== 'closing') finish()
        }
        const timer = setTimeout(finish, LIMIT_MS)

        listeners.add(check)
    })
}

const subscribe = (listener: () => void) => {
    listeners.add(listener)

    return () => {
        listeners.delete(listener)
    }
}

/** `overlayState()` for a component that has to follow it. */
export const useOverlayState = () =>
    useSyncExternalStore(subscribe, overlayState)

/** Registers a popup while the calling component is mounted. */
export const useOverlayPresence = (open: boolean) => {
    const [id] = useState(() => Symbol('overlay'))

    useLayoutEffect(() => {
        if (overlays.size === 0) rememberFocus()

        overlays.set(id, open)
        changed()
    }, [id, open])

    useLayoutEffect(
        () => () => {
            overlays.delete(id)
            if (overlays.size === 0) returnFocus()
            changed()
        },
        [id]
    )
}
