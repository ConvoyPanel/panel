import { type RefObject, useEffect } from 'react'

/**
 * Opens the phone's keyboard. Android's back gesture closes it and leaves the
 * focus, so the field has to get the focus again.
 */
export const openKeyboard = (field: HTMLElement | null) => {
    const height = window.visualViewport?.height ?? 0
    const isOpen = document.documentElement.clientHeight - height > 100
    if (!isOpen) field?.blur()
    field?.focus({ preventScroll: true })
}

/**
 * Sizes the page to what a phone's keyboard leaves free. The keyboard covers a
 * page instead of resizing it, so its last lines would be behind the keys.
 */
const useKeyboardRoom = (
    page: RefObject<HTMLDivElement | null>,
    isUsed: boolean
) => {
    useEffect(() => {
        const element = page.current
        const viewport = window.visualViewport
        if (!isUsed || !element || !viewport) return

        const update = () => {
            // Zoomed in, the viewport is small without a keyboard.
            if (viewport.scale > 1.01) return

            element.style.height = `${viewport.height}px`
            // Safari moves the page to show the field that has the focus.
            element.style.translate = `0 ${viewport.offsetTop}px`
        }

        update()
        viewport.addEventListener('resize', update)
        viewport.addEventListener('scroll', update)

        return () => {
            viewport.removeEventListener('resize', update)
            viewport.removeEventListener('scroll', update)
            element.style.height = ''
            element.style.translate = ''
        }
    }, [page, isUsed])
}

export default useKeyboardRoom
