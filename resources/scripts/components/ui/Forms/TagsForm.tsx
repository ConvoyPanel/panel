import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconX } from '@tabler/icons-react'
import { KeyboardEvent, ReactNode, useId, useState } from 'react'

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
}

/** Lowercased and trimmed, the same way the panel stores a tag. */
const normalize = (value: string) => value.trim().toLowerCase()

/**
 * A list of short labels typed into one field. Enter, comma or space adds what
 * has been typed; Backspace on an empty field removes the last one.
 */
const TagsForm = ({
    name,
    label,
    description,
    placeholder,
    suggestions = [],
    disabled,
    'aria-label': ariaLabel,
}: Props) => {
    const { t } = useLingui()
    const [draft, setDraft] = useState('')
    const listId = useId()

    return (
        <FormField
            name={name}
            render={({ field, formState }) => {
                const tags: string[] = field.value ?? []
                const isDisabled = disabled
                // Not disabled while saving (see InputForm), but the tags
                // can't change either.
                const isSaving = formState.isSubmitting

                const commit = () => {
                    const tag = normalize(draft)
                    setDraft('')

                    if (tag && !tags.includes(tag) && !isSaving) {
                        field.onChange([...tags, tag])
                    }
                }

                const remove = (tag: string) => {
                    if (!isSaving) field.onChange(tags.filter(t => t !== tag))
                }

                const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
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
                                        'rounded-tile bg-hover text-hint text-foreground inline-flex h-6 items-center gap-1.5 pl-2',
                                        // A field that can't change shows its
                                        // tags without a remove button.
                                        isDisabled ? 'pr-2' : 'pr-1.5'
                                    )}
                                >
                                    {tag}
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
                                    onChange={e => setDraft(e.target.value)}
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
