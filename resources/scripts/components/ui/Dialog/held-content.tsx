import {
    type ReactNode,
    type RefObject,
    createContext,
    memo,
    useContext,
    useRef,
    useState,
} from 'react'

import { useOverlayBack } from '@/lib/overlay-back.ts'
import { useOverlayPresence } from '@/lib/overlays.ts'

/**
 * Whether the dialog, drawer or sheet around this content is open. `true`
 * outside one of our roots, so content never holds by accident.
 */
const RootOpenContext = createContext(true)

/** The same for the popup a root sits in: one inside another closes with it. */
const PopupOpenContext = createContext(true)

export const RootOpenProvider = ({
    value,
    children,
}: {
    value: boolean
    children?: ReactNode
}) => (
    <RootOpenContext.Provider value={useContext(PopupOpenContext) && value}>
        {children}
    </RootOpenContext.Provider>
)

export const useRootOpen = () => useContext(RootOpenContext)

/**
 * Goes inside a popup, which mounts it for as long as the popup is on screen,
 * and reports that to `lib/overlays.ts`.
 */
export const OverlayPresence = () => {
    useOverlayPresence(useRootOpen())

    return null
}

/** Base UI's `actionsRef` on every root but the select's. */
interface RootActions {
    close: () => void
}

/**
 * For the `actionsRef` of a root: Back closes it on a phone (lib/overlay-back.ts).
 */
export const useCloseOnBack = <Actions extends RootActions>(
    open: boolean,
    actionsRef?: RefObject<Actions | null>
) => {
    const ownRef = useRef<Actions | null>(null)
    const ref = actionsRef ?? ownRef

    useOverlayBack(open, () => ref.current?.close())

    return ref
}

/**
 * The open state a root reports to its content: the `open` prop when the
 * caller controls it, otherwise the last change Base UI let through.
 */
export const useTrackedOpen = <Details extends { isCanceled: boolean }>(
    { open, defaultOpen }: { open?: boolean; defaultOpen?: boolean },
    onOpenChange?: (open: boolean, details: Details) => void
) => {
    const [uncontrolled, setUncontrolled] = useState(defaultOpen ?? false)

    const track = (next: boolean, details: Details) => {
        onOpenChange?.(next, details)

        if (!details.isCanceled) setUncontrolled(next)
    }

    return [open ?? uncontrolled, track, setUncontrolled] as const
}

const Held = memo(
    ({ children }: { open: boolean; children?: ReactNode }) => children,
    // Closed: skip the render and keep the last one.
    (_, next) => !next.open
)

/**
 * Keeps the content as it last rendered while open, for as long as the popup
 * stays on screen to animate out.
 *
 * Callers drop what a dialog shows the moment it closes: `open={target !==
 * null}` and then `target` is gone, a store forgets the selected row, a
 * mutation stops pending. Base UI keeps the popup mounted through its exit
 * transition, so without this the title, fields and buttons empty out while it
 * fades. Form fields that subscribe to react-hook-form still re-render on a
 * reset; clear those in `onOpenChangeComplete`, after the popup is gone.
 */
export const HoldWhileClosing = ({ children }: { children?: ReactNode }) => {
    const open = useRootOpen()

    return (
        <PopupOpenContext.Provider value={open}>
            <Held open={open}>{children}</Held>
        </PopupOpenContext.Provider>
    )
}
