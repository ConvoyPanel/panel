import {
    type RefObject,
    createContext,
    useCallback,
    useContext,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

/** What Base UI's dialog and drawer both report about a change. */
interface ChangeDetails {
    /** `outside-press`, `escape-key`, `swipe`, `close-press` (Cancel, the X)… */
    reason: string
    cancel: () => void
}

interface RootActions {
    close: () => void
}

interface RootProps<Actions, Details> {
    onOpenChange?: (open: boolean, details: Details) => void
    onOpenChangeComplete?: (open: boolean) => void
    actionsRef?: RefObject<Actions | null>
}

/** Something typed into a dialog, and how to put it back. */
interface Typed {
    isDirty: boolean
    reset?: () => void
}

interface Dismissal {
    /** Popovers open over the dialog that take the next outside press. */
    holds: RefObject<number>
    typed: Map<symbol, Typed>
    /** Whether closing would lose something that was typed. */
    isDirty: () => boolean
    /** Whether there is anything to type into, so the question is ready. */
    isGuarded: boolean
    setGuarded: (guarded: boolean) => void
    /** "Discard your changes?" is on screen (`DiscardQuestion`). */
    isAsking: boolean
    keepEditing: () => void
    discard: () => void
}

const DismissalContext = createContext<Dismissal | null>(null)

export const DismissalProvider = DismissalContext.Provider

/** The enclosing dialog's, or null outside one. */
export const useDismissal = () => useContext(DismissalContext)

/**
 * How a dialog, drawer or sheet closes, for its root.
 *
 * Cancel and the X close at once. A press outside, Escape, a swipe or Back can
 * be an accident, so with something typed they ask first. Whichever way it
 * closed, what was typed is put back once the popup is gone, and the dialog
 * opens clean the next time.
 */
export const useDismissalRoot = <
    Actions extends RootActions,
    Details extends ChangeDetails,
>({
    onOpenChange,
    onOpenChangeComplete,
    actionsRef,
}: RootProps<Actions, Details>) => {
    const ownActions = useRef<Actions | null>(null)
    const actions = actionsRef ?? ownActions
    const holds = useRef(0)
    const [typed] = useState(() => new Map<symbol, Typed>())
    const discarding = useRef(false)
    const [isGuarded, setGuarded] = useState(false)
    const [isAsking, setAsking] = useState(false)

    const isDirty = useCallback(
        () => [...typed.values()].some(({ isDirty }) => isDirty),
        [typed]
    )

    const dismissal = useMemo<Dismissal>(
        () => ({
            holds,
            typed,
            isDirty,
            isGuarded,
            setGuarded,
            isAsking,
            keepEditing: () => setAsking(false),
            // The question stays open, so the two leave together (app.css).
            discard: () => {
                discarding.current = true
                actions.current?.close()
                discarding.current = false
            },
        }),
        [actions, typed, isDirty, isGuarded, isAsking]
    )

    return {
        dismissal,
        actionsRef: actions,
        onOpenChange: (open: boolean, details: Details) => {
            if (!open && details.reason === 'outside-press' && holds.current) {
                details.cancel()

                return
            }

            if (
                !open &&
                !discarding.current &&
                details.reason !== 'close-press' &&
                isDirty()
            ) {
                details.cancel()
                setAsking(true)

                return
            }

            onOpenChange?.(open, details)
        },
        onOpenChangeComplete: (open: boolean) => {
            if (!open) {
                setAsking(false)
                typed.forEach(({ reset }) => reset?.())
            }

            onOpenChangeComplete?.(open)
        },
    }
}

/**
 * Keeps the enclosing dialog open while `active`, for anything that layers over
 * it and closes on its own outside press. A no-op outside a dialog.
 *
 * A popover portals out of the dialog's DOM, so the press that dismisses it
 * reads to the dialog as a press outside itself and closes both at once: pick a
 * server in a combobox, click away to shut the list, and the whole form goes
 * with it. Escape already goes to the popover alone.
 */
export const useHoldDialogDismiss = (active: boolean) => {
    const holds = useDismissal()?.holds

    useEffect(() => {
        if (!holds || !active) return

        holds.current += 1

        return () => {
            holds.current = Math.max(holds.current - 1, 0)
        }
    }, [holds, active])
}

interface DiscardGuardProps {
    /** Whether closing would lose something. */
    isDirty: boolean
    /** Puts it back the way the dialog should open the next time. */
    reset?: () => void
}

/**
 * Goes in a dialog with something to type into. `Form` brings its own; this is
 * for a dialog that keeps what was typed somewhere else. Nothing outside a
 * dialog.
 */
export const DiscardGuard = ({ isDirty, reset }: DiscardGuardProps) => {
    const dismissal = useDismissal()
    const [id] = useState(() => Symbol('typed'))
    const typed = dismissal?.typed
    const setGuarded = dismissal?.setGuarded

    useLayoutEffect(() => {
        typed?.set(id, { isDirty, reset })
    })

    useLayoutEffect(() => {
        if (!typed || !setGuarded) return

        setGuarded(true)

        return () => {
            typed.delete(id)
            setGuarded(typed.size > 0)
        }
    }, [id, typed, setGuarded])

    return null
}
