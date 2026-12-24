/**
 * What people typed into forms and haven't saved, read from the page itself:
 * dialogs and pages keep their forms in different places, and only a few
 * register for `useUnsavedChanges`.
 */
type Field = HTMLInputElement | HTMLTextAreaElement

const typed = new Set<Field>()
const submitted = new Set<HTMLFormElement>()

const isField = (target: EventTarget | null): target is Field =>
    target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement

const onInput = ({ target }: Event) => {
    if (!isField(target) || !target.form) return

    typed.add(target)
    submitted.delete(target.form)
}

const onSubmit = ({ target }: Event) => {
    if (target instanceof HTMLFormElement) submitted.add(target)
}

/** Starts watching. Returns the function that stops it. */
export const watchTypedText = () => {
    document.addEventListener('input', onInput, true)
    document.addEventListener('submit', onSubmit, true)

    return () => {
        document.removeEventListener('input', onInput, true)
        document.removeEventListener('submit', onSubmit, true)
        typed.clear()
        submitted.clear()
    }
}

/** The submitted forms were saved, so their text isn't at risk any more. */
export const forgetSubmittedText = () => {
    for (const field of typed) {
        if (field.form && submitted.has(field.form)) typed.delete(field)
    }
    submitted.clear()
}

/** Whether a form on the page holds text that leaving would lose. */
export const hasTypedText = (): boolean => {
    for (const field of typed) {
        if (!field.isConnected) typed.delete(field)
        else if (field.value !== '') return true
    }

    return false
}
