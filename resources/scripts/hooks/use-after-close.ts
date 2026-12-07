import { useRef } from 'react'

/**
 * Work to run once a dialog has finished closing, such as resetting the form
 * it just submitted. A reset before the exit transition ends empties the
 * fields while the popup is still fading out.
 *
 * ```tsx
 * const [afterClose, onOpenChangeComplete] = useAfterClose()
 *
 * afterClose(() => form.reset())
 * setOpen(false)
 *
 * <ResponsiveDialog onOpenChangeComplete={onOpenChangeComplete}>
 * ```
 */
const useAfterClose = () => {
    const queued = useRef<(() => void) | null>(null)

    const afterClose = (work: () => void) => {
        queued.current = work
    }

    const onOpenChangeComplete = (open: boolean) => {
        if (open) return

        const work = queued.current

        queued.current = null
        work?.()
    }

    return [afterClose, onOpenChangeComplete] as const
}

export default useAfterClose
