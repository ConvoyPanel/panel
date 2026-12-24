import { tagsProblem } from '@/features/policies/target.ts'
import {
    useServerTags,
    useUpdateServerTags,
} from '@/features/servers/admin/api.ts'
import { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconChevronDown, IconPlus } from '@tabler/icons-react'
import { AxiosError } from 'axios'
import { useRef, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { CheckboxMark } from '@/components/ui/Checkbox'
import {
    Command,
    CommandEmpty,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
import {
    Popover,
    PopoverContent,
    PopoverFooter,
    PopoverTrigger,
} from '@/components/ui/Popover'
import { toast } from '@/components/ui/Toast'

/** `value` for the row that adds what was typed. A tag can't have a space. */
const ADD = 'add tag'

interface Props {
    servers: Server[]
    onDone?: () => void
}

/**
 * Tags on every selected server at once, in the server list's selection bar.
 * A tag only some of them have shows a dash and how many, and stays as it is
 * unless it's clicked.
 */
const ServerBulkTags = ({ servers, onDone }: Props) => {
    const { t } = useLingui()
    const { data: used } = useServerTags()
    const { mutateAsync: update, isPending } = useUpdateServerTags()
    const [open, setOpen] = useState(false)
    const [query, setQuery] = useState('')
    const listRef = useRef<HTMLDivElement>(null)
    /** What was clicked: true puts the tag on all of them, false takes it off. */
    const [picked, setPicked] = useState<Record<string, boolean>>({})

    const total = servers.length
    const countOf = (tag: string) =>
        servers.filter(server => server.tags.includes(tag)).length
    const countAfter = (tag: string) =>
        tag in picked ? (picked[tag] ? total : 0) : countOf(tag)

    const draft = query.trim().toLowerCase()
    const tags = [
        ...new Set([
            ...(used ?? []).map(({ tag }) => tag),
            ...servers.flatMap(server => server.tags),
            ...Object.keys(picked),
        ]),
    ].sort()
    const shown = tags.filter(tag => tag.includes(draft))
    const problem = draft === '' ? null : tagsProblem([draft])
    const canAdd = draft !== '' && !problem && !tags.includes(draft)

    const add = tags.filter(tag => picked[tag] && countOf(tag) < total)
    const remove = tags.filter(tag => picked[tag] === false && countOf(tag) > 0)

    /** On all of them, on none, and for a tag some have, back to those. */
    const toggle = (tag: string) => {
        const { [tag]: before, ...rest } = picked
        const isOnSome = countOf(tag) > 0 && countOf(tag) < total

        if (before === false && isOnSome) setPicked(rest)
        else setPicked({ ...picked, [tag]: countAfter(tag) < total })

        if (tag !== draft) return
        setQuery('')
        // The list starts at its top again, and the new tag can be anywhere in it.
        requestAnimationFrame(() =>
            listRef.current
                ?.querySelector(`[data-tag="${tag}"]`)
                ?.scrollIntoView({ block: 'nearest' })
        )
    }

    const onOpenChange = (next: boolean) => {
        if (next) {
            setPicked({})
            setQuery('')
        }
        setOpen(next)
    }

    const save = async () => {
        try {
            await update({
                servers: servers.map(server => server.uuid),
                add,
                remove,
            })
            setOpen(false)
            const name = isolate(servers[0].name)
            toast.add({
                title:
                    total === 1
                        ? t`Tags saved on ${name}`
                        : plural(total, {
                              one: 'Tags saved on # server',
                              other: 'Tags saved on # servers',
                          }),
                type: 'success',
            })
            onDone?.()
        } catch (e) {
            toast.add({
                title:
                    e instanceof AxiosError && e.response?.data?.message
                        ? e.response.data.message
                        : t`Couldn't save the tags.`,
                type: 'error',
            })
        }
    }

    return (
        <Popover open={open} onOpenChange={onOpenChange}>
            <PopoverTrigger asChild>
                <Button variant='outline'>
                    <Trans>Tags</Trans>
                    <IconChevronDown className='size-4' />
                </Button>
            </PopoverTrigger>
            <PopoverContent
                align='start'
                side='top'
                sideOffset={8}
                className='w-72'
                aria-label={t`Tags`}
            >
                <Command shouldFilter={false}>
                    <CommandInput
                        value={query}
                        onValueChange={setQuery}
                        placeholder={t`Find or add a tag`}
                        aria-label={t`Find or add a tag`}
                    />
                    <CommandList ref={listRef} className='max-h-60'>
                        <CommandEmpty>{problem ?? t`No tags`}</CommandEmpty>
                        {/* First, so Enter adds what was typed and not a
                            longer tag that contains it. */}
                        {canAdd && (
                            <CommandItem
                                value={ADD}
                                onSelect={() => toggle(draft)}
                            >
                                <IconPlus
                                    className='text-muted-foreground'
                                    stroke={2}
                                />
                                <span className='truncate'>
                                    {t`Add ${draft}`}
                                </span>
                            </CommandItem>
                        )}
                        {shown.map(tag => {
                            const count = countAfter(tag)
                            const state =
                                count === 0
                                    ? false
                                    : count === total
                                      ? true
                                      : 'mixed'

                            return (
                                <CommandItem
                                    key={tag}
                                    value={tag}
                                    data-tag={tag}
                                    aria-checked={state}
                                    onSelect={() => toggle(tag)}
                                >
                                    <CheckboxMark checked={state} />
                                    <span className='min-w-0 flex-1 truncate'>
                                        {tag}
                                    </span>
                                    {state === 'mixed' && (
                                        <span className='text-hint text-muted-foreground whitespace-nowrap tabular-nums'>
                                            {t`${count} of ${total}`}
                                        </span>
                                    )}
                                </CommandItem>
                            )
                        })}
                    </CommandList>
                </Command>
                {/* Outside the command, which takes Enter for its own rows. */}
                <PopoverFooter className='justify-end pl-1.5'>
                    <Button
                        type='button'
                        variant='ghost'
                        size='sm'
                        onClick={() => setOpen(false)}
                    >
                        <Trans>Cancel</Trans>
                    </Button>
                    <Button
                        type='button'
                        size='sm'
                        loading={isPending}
                        disabled={add.length + remove.length === 0}
                        onClick={save}
                    >
                        <Trans>Save tags</Trans>
                    </Button>
                </PopoverFooter>
            </PopoverContent>
        </Popover>
    )
}

export default ServerBulkTags
