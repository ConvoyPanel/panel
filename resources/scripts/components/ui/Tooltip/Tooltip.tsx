import * as TooltipPrimitive from '@radix-ui/react-tooltip'
import {
    ComponentPropsWithoutRef,
    createContext,
    useContext,
    useMemo,
    useState,
} from 'react'

interface TooltipState {
    open: boolean
    setOpen: (open: boolean) => void
}

const TooltipStateContext = createContext<TooltipState | null>(null)

/** For the trigger, which opens the tooltip on a tap. */
export const useTooltipState = () => useContext(TooltipStateContext)

/**
 * Radix's tooltip with its open state in reach: Radix ignores touch, and what
 * a tooltip says is often nowhere else on the page (`TooltipTrigger`).
 */
const Tooltip = ({
    open: givenOpen,
    onOpenChange,
    defaultOpen = false,
    ...props
}: ComponentPropsWithoutRef<typeof TooltipPrimitive.Root>) => {
    const [ownOpen, setOwnOpen] = useState(defaultOpen)
    const open = givenOpen ?? ownOpen

    const state = useMemo(
        () => ({
            open,
            setOpen: (next: boolean) => {
                setOwnOpen(next)
                onOpenChange?.(next)
            },
        }),
        [open, onOpenChange]
    )

    return (
        <TooltipStateContext.Provider value={state}>
            <TooltipPrimitive.Root
                open={open}
                onOpenChange={state.setOpen}
                {...props}
            />
        </TooltipStateContext.Provider>
    )
}

export default Tooltip
