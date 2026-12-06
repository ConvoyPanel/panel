import { cn } from '@/utils'
import { IconX } from '@tabler/icons-react'
import { KeyboardEvent, ReactNode, useId, useState } from 'react'

import {
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'

interface Props {
    name: string
    label?: string
    description?: ReactNode
    placeholder?: string
    /** Offered as completions while typing, such as the tags already in use. */
    suggestions?: string[]
    disabled?: boolean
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
}: Props) => {
    const [draft, setDraft] = useState('')
    const listId = useId()

    return (
        <FormField
            name={name}
            render={({ field, formState }) => {
                const tags: string[] = field.value ?? []
                const isDisabled = disabled || formState.isSubmitting

                const commit = () => {
                    const tag = normalize(draft)
                    setDraft('')

                    if (tag && !tags.includes(tag)) {
                        field.onChange([...tags, tag])
                    }
                }

                const remove = (tag: string) =>
                    field.onChange(tags.filter(t => t !== tag))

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
                            className={cn(
                                'border-input focus-within:border-ring focus-within:ring-ring/50 has-aria-invalid:border-destructive has-aria-invalid:ring-destructive/20 dark:bg-input/30 bg-background flex min-h-8 w-full flex-wrap items-center gap-1 rounded-lg border px-1.5 py-1 transition-colors focus-within:ring-3 has-aria-invalid:ring-3',
                                isDisabled && 'pointer-events-none opacity-50'
                            )}
                        >
                            {tags.map(tag => (
                                <span
                                    key={tag}
                                    className={
                                        'bg-secondary text-secondary-foreground inline-flex h-6 items-center gap-1 rounded-md pr-1 pl-2 text-xs font-medium'
                                    }
                                >
                                    {tag}
                                    <button
                                        type={'button'}
                                        aria-label={`Remove ${tag}`}
                                        className={
                                            'text-muted-foreground hover:text-foreground rounded-sm'
                                        }
                                        onClick={() => remove(tag)}
                                    >
                                        <IconX className={'size-3'} />
                                    </button>
                                </span>
                            ))}
                            <FormControl>
                                <input
                                    ref={field.ref}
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
                                    onChange={e => setDraft(e.target.value)}
                                    onKeyDown={onKeyDown}
                                    onBlur={() => {
                                        commit()
                                        field.onBlur()
                                    }}
                                    className={
                                        'placeholder:text-muted-foreground h-6 min-w-24 flex-1 bg-transparent px-1 text-base outline-none md:text-sm'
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
