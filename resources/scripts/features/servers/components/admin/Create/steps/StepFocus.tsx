import { useEffect, useRef } from 'react'

const FIELDS =
    'input:not([type=hidden], [aria-hidden=true], :disabled), textarea:not(:disabled), [role=combobox]:not(:disabled, [aria-disabled=true])'

/**
 * Takes keyboard focus along when the step changes: to the first field of the
 * new step, or to the one that needs fixing. Otherwise it stays on Continue,
 * which comes after every field. A step without fields, and every step on a
 * touch screen, where a field would bring up the keyboard, gets its first
 * heading instead.
 *
 * Rendered next to the steps, inside the element that holds them.
 */
const StepFocus = ({ step }: { step: number }) => {
    const ref = useRef<HTMLSpanElement>(null)
    const shown = useRef(step)

    useEffect(() => {
        if (shown.current === step) return
        shown.current = step

        const steps = ref.current?.parentElement
        const field = window.matchMedia('(pointer: coarse)').matches
            ? null
            : (steps?.querySelector<HTMLElement>(
                  ':is(input, textarea, [role=combobox])[aria-invalid=true]'
              ) ?? steps?.querySelector<HTMLElement>(FIELDS))
        const heading = steps?.querySelector<HTMLElement>('h2')

        if (!field && heading) heading.tabIndex = -1
        ;(field ?? heading)?.focus({ preventScroll: !field })
    }, [step])

    return <span ref={ref} hidden />
}

export default StepFocus
