import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconX } from '@tabler/icons-react'
import { KeyboardEvent, ReactNode, useEffect, useId, useState } from 'react'
import { useFormState } from 'react-hook-form'

import {
    fieldFocusWithin,
    fieldInvalidWithin,
    fieldSurface,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'
import {
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
    useFormAccess,
} from '@/components/ui/Form'
import { technicalInput } from '@/components/ui/Input/technical.ts'

interface Props {
    'name': string
    'label'?: string
    /** Its name where the card's title stands in for a label. */
    'aria-label'?: string
    'description'?: ReactNode
    'placeholder'?: string
    /** Offered as completions while typing, such as the tags already in use. */
    'suggestions'?: string[]
    'disabled'?: boolean
    /** For a form without a Save button: what is typed counts once it's a tag. */
    'savesAsYouGo'?: boolean
}

/** Lowercased and trimmed, the same way the panel stores a tag. */
const normalize = (value: string) => value.trim().toLowerCase()

/**
 * A list of short labels typed into one field. Enter, comma or space adds what
 * has been typed, and a pasted list is split at them; Backspace on an empty
 * field removes the last one. What is still being typed is part of the form's
 * value, so Save turns on for it and takes it along.
 */
const TagsForm = ({
    name,
    label,
    description,
    placeholder,
    suggestions = [],
    disabled,
    'aria-label': ariaLabel,
    savesAsYouGo = false,
}: Props) => {
    const { t } = useLingui()
    const [draft, setDraft] = useState('')
    /** The draft as it stands at the end of the form's value, or null. */
    const [pending, setPending] = useState<string | null>(null)
    const listId = useId()
    const canEdit = useFormAccess()
    const { isSubmitting } = useFormState()

    // Saved along with the rest, so it's a tag from here on.
    useEffect(() => {
        if (!isSubmitting) return
        setDraft('')
        setPending(null)
    }, [isSubmitting])

    return (
        <FormField
            name={name}
            render={({ field, formState }) => {
                const value: string[] = field.value ?? []
                const tags =
                    pending !== null && value.at(-1) === pending
                        ? value.slice(0, -1)
                        : value
                const isDisabled = disabled || !canEdit
                // Not disabled while saving (see InputForm), but the tags
                // can't change either.
                const isSaving = formState.isSubmitting

                const setValue = (next: string[]) => {
                    if (next.join() !== value.join()) field.onChange(next)
                }

                /**
                 * Takes what is in the input: everything up to its last
                 * separator is a tag, and the rest is still being typed. A
                 * phone's keyboard doesn't report the key, so the separators
                 * are read from the text.
                 */
                const type = (text: string) => {
                    if (isSaving) return

                    const parts = text.split(/[\s,]+/)
                    const rest = parts.pop() ?? ''
                    const added = [
                        ...new Set([
                            ...tags,
                            ...parts.map(normalize).filter(Boolean),
                        ]),
                    ]
                    const typed = normalize(rest)
                    const isPending =
                        !savesAsYouGo && typed !== '' && !added.includes(typed)

                    setDraft(rest)
                    setPending(isPending ? typed : null)
                    setValue(isPending ? [...added, typed] : added)
                }

                const commit = () => type(`${draft},`)

                const remove = (tag: string) => {
                    if (!isSaving) field.onChange(value.filter(t => t !== tag))
                }

                const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
                    // Enter picks a word in an input method's list as well.
                    if (event.nativeEvent.isComposing) return

                    if ([',', ' ', 'Enter'].includes(event.key)) {
                        event.preventDefault()
                        commit()
                    } else if (
                        event.key === 'Backspace' &&
                        draft === '' &&
                        tags.length > 0
                    ) {
                        remove(tags[tags.length - 1])
                    }
                }

                return (
                    <FormItem>
                        {label && <FormLabel>{label}</FormLabel>}
                        <div
                            // The field surface, holding 24px chips 6px apart
                            // (Components board, "Tags").
                            className={cn(
                                fieldSurface,
                                fieldTransition,
                                fieldFocusWithin,
                                fieldInvalidWithin,
                                'flex min-h-9 w-full flex-wrap items-center gap-1.5 p-1.5',
                                isDisabled &&
                                    'bg-field-off text-faint pointer-events-none shadow-[inset_0_0_0_1px_var(--hairline)]'
                            )}
                        >
                            {tags.map(tag => (
                                <span
                                    key={tag}
                                    className={cn(
                                        // The dark field's own fill is as
                                        // light as the hover one.
                                        'rounded-tile bg-hover dark:bg-foreground/15 text-hint text-foreground inline-flex h-6 max-w-full items-center gap-1.5 pl-2',
                                        // A field that can't change shows its
                                        // tags without a remove button.
                                        isDisabled ? 'pr-2' : 'pr-1.5'
                                    )}
                                >
                                    <span className={'truncate'}>{tag}</span>
                                    {!isDisabled && (
                                        <button
                                            type={'button'}
                                            aria-label={t`Remove ${tag}`}
                                            className={
                                                'text-faint hover:text-foreground focus-visible:shadow-focus rounded-sm outline-none'
                                            }
                                            onClick={() => remove(tag)}
                                        >
                                            <IconX
                                                className={'size-[11px]'}
                                                stroke={2.4}
                                            />
                                        </button>
                                    )}
                                </span>
                            ))}
                            <FormControl>
                                <input
                                    ref={field.ref}
                                    aria-label={ariaLabel}
                                    {...technicalInput}
                                    value={draft}
                                    list={
                                        suggestions.length > 0
                                            ? listId
                                            : undefined
                                    }
                                    placeholder={
                                        tags.length === 0
                                            ? placeholder
                                            : undefined
                                    }
                                    disabled={isDisabled}
                                    readOnly={isSaving}
                                    onChange={e => type(e.target.value)}
                                    onKeyDown={onKeyDown}
                                    onBlur={() => {
                                        commit()
                                        field.onBlur()
                                    }}
                                    className={
                                        'placeholder:text-faint h-6 min-w-24 flex-1 bg-transparent px-1.5 text-base outline-none md:text-sm pointer-coarse:text-base'
                                    }
                                />
                            </FormControl>
                            {suggestions.length > 0 && (
                                <datalist id={listId}>
                                    {suggestions
                                        .filter(s => !tags.includes(s))
                                        .map(s => (
                                            <option key={s} value={s} />
                                        ))}
                                </datalist>
                            )}
                        </div>
                        {description && (
                            <FormDescription>{description}</FormDescription>
                        )}
                        <FormMessage />
                    </FormItem>
                )
            }}
        />
    )
}

export default TagsForm
