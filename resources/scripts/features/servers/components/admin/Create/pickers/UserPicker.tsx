import { useUser as useCurrentUser } from '@/features/auth/api.ts'
import { getUsers, useUser, userQueries } from '@/features/users/api.ts'
import UserFormDialog from '@/features/users/components/UserFormDialog.tsx'
import { AdminUser } from '@/types/admin/user.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import { IconCheck, IconUserPlus } from '@tabler/icons-react'
import { keepPreviousData, useInfiniteQuery } from '@tanstack/react-query'
import { useEffect, useRef, useState } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Badge } from '@/components/ui/Badge.tsx'
import {
    Command,
    CommandEmpty,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'
import Spinner from '@/components/ui/Spinner.tsx'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

import PickerTrigger from './PickerTrigger'

const PER_PAGE = 25

/** The "Create user" row's value; every other row's is the user's id. */
const CREATE = 'create'

/** What was typed, put in the field of Add user it belongs in. */
const asDraft = (text: string) =>
    text.includes('@') ? { name: '', email: text } : { name: text, email: '' }

/**
 * The server's owner, shown by avatar and name (Components board, "Owner").
 * A guest can't own a server (OwnerIsNotAGuest), so guests are listed but
 * can't be picked.
 *
 * The rows trail the search text by a request, so nothing is highlighted
 * until they match it: Enter must not give the server to whoever was on top
 * of the previous list.
 */
const UserPicker = ({ label }: { label?: string }) => {
    const { t } = useLingui()
    const { setValue } = useFormContext()
    const value = useWatch({ name: 'userId' })
    const { data: me } = useCurrentUser()
    const canCreate = me?.adminPermissions?.includes('users.manage') ?? false
    const [open, setOpen] = useState(false)
    const [query, setQuery] = useState('')
    const [debouncedQuery] = useDebouncedValue(query, 150)
    // The row that was clicked, so the trigger shows it at once rather than
    // waiting on the user's own record.
    const [picked, setPicked] = useState<AdminUser | null>(null)
    // The row the keyboard or the pointer moved to, and the search it was for.
    const [moved, setMoved] = useState<{ query: string; row: string } | null>(
        null
    )
    const enterHeld = useRef(false)
    // Mounted with the first new account rather than with every server form.
    const [adding, setAdding] = useState(false)
    const [draft, setDraft] = useState<ReturnType<typeof asDraft> | null>(null)

    useHoldDialogDismiss(open)

    const id = value ? Number(value) : null
    const { data: fetched } = useUser(picked?.id === id ? null : id)
    const selected = picked?.id === id ? picked : fetched

    const {
        data,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
        isPlaceholderData,
        isError,
    } = useInfiniteQuery({
        queryKey: ['admin', 'users', 'picker', debouncedQuery],
        queryFn: ({ pageParam }) =>
            getUsers({
                page: pageParam,
                perPage: PER_PAGE,
                filters: { '*': debouncedQuery },
            }),
        initialPageParam: 1,
        getNextPageParam: (last, pages) =>
            last.items.length < PER_PAGE ? undefined : pages.length + 1,
        placeholderData: keepPreviousData,
        enabled: open,
    })

    const users = data?.pages.flatMap(page => page.items) ?? []
    const eligible = users.filter(user => user.type !== 'guest')
    const term = query.trim()
    const isSettled = debouncedQuery === query && !!data && !isPlaceholderData
    const isTaken = users.some(
        ({ email }) => email.toLowerCase() === term.toLowerCase()
    )
    // Under a search, or once the whole list is on screen.
    const showCreate =
        canCreate &&
        isSettled &&
        !isTaken &&
        (term !== '' || hasNextPage === false)

    const rows = [
        ...eligible.map(user => String(user.id)),
        ...(showCreate ? [CREATE] : []),
    ]
    const wanted = moved?.query === query ? moved.row : String(value ?? '')
    const highlighted = !isSettled
        ? ''
        : rows.includes(wanted)
          ? wanted
          : (rows[0] ?? '')

    const pick = (user: AdminUser) => {
        setPicked(user)
        setValue('userId', String(user.id), {
            shouldDirty: true,
            shouldTouch: true,
            shouldValidate: true,
        })
        setOpen(false)
    }

    // Enter pressed before the rows were in: take the only match. With several
    // the first one gets the highlight and a second Enter, now that it can be
    // read.
    useEffect(() => {
        if (!isSettled || !enterHeld.current) return

        enterHeld.current = false

        if (eligible.length === 1) pick(eligible[0]!)
    }, [isSettled])

    return (
        <FormField
            name={'userId'}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>{label ?? t`Owner`}</FormLabel>
                    <Popover
                        open={open}
                        onOpenChange={setOpen}
                        // After the popover has faded, so the list doesn't
                        // change under it on the way out.
                        onOpenChangeComplete={next => {
                            if (next) return

                            enterHeld.current = false
                            setQuery('')
                            setMoved(null)
                        }}
                    >
                        <FormControl>
                            <PopoverTrigger
                                render={
                                    <PickerTrigger
                                        ref={field.ref}
                                        onBlur={field.onBlur}
                                        mark={
                                            selected ? (
                                                <UserAvatar
                                                    name={selected.name}
                                                    src={selected.avatarUrl}
                                                    className={
                                                        'size-5 text-[11px]'
                                                    }
                                                />
                                            ) : undefined
                                        }
                                        title={selected?.name}
                                        placeholder={t`Select a user`}
                                    />
                                }
                            />
                        </FormControl>
                        <PopoverContent
                            align={'start'}
                            className={'w-(--anchor-width) min-w-72'}
                        >
                            <Command
                                shouldFilter={false}
                                value={highlighted}
                                onValueChange={row => {
                                    // cmdk also moves to the first row by
                                    // itself, before the new ones are in.
                                    if (isSettled) setMoved({ query, row })
                                }}
                                onKeyDown={event => {
                                    if (
                                        event.key !== 'Enter' ||
                                        event.nativeEvent.isComposing ||
                                        isSettled
                                    )
                                        return

                                    event.preventDefault()
                                    enterHeld.current = term !== ''
                                }}
                            >
                                <CommandInput
                                    value={query}
                                    onValueChange={next => {
                                        enterHeld.current = false
                                        setQuery(next)
                                    }}
                                    placeholder={t`Search users`}
                                    trailing={
                                        !isSettled &&
                                        !isError && (
                                            <Spinner
                                                className={'size-3.5 shrink-0'}
                                            />
                                        )
                                    }
                                />
                                <CommandList
                                    className={'h-[244px] max-h-none'}
                                    onScroll={event => {
                                        const list = event.currentTarget
                                        if (
                                            hasNextPage &&
                                            !isFetchingNextPage &&
                                            list.scrollTop +
                                                list.clientHeight >=
                                                list.scrollHeight - 48
                                        ) {
                                            fetchNextPage()
                                        }
                                    }}
                                >
                                    {isError && (
                                        <CommandEmpty>
                                            <Trans>
                                                Couldn't load the users
                                            </Trans>
                                        </CommandEmpty>
                                    )}
                                    {isSettled && users.length === 0 && (
                                        <p
                                            className={
                                                'text-muted-foreground px-2 py-6 text-center text-sm'
                                            }
                                        >
                                            <Trans>No users found</Trans>
                                        </p>
                                    )}
                                    {users.map(user => {
                                        const isGuest = user.type === 'guest'

                                        return (
                                            <CommandItem
                                                key={user.id}
                                                value={String(user.id)}
                                                disabled={isGuest}
                                                onSelect={() => pick(user)}
                                            >
                                                <UserAvatar
                                                    name={user.name}
                                                    src={user.avatarUrl}
                                                    className={
                                                        'size-5 text-[11px]'
                                                    }
                                                />
                                                <span
                                                    className={
                                                        'flex min-w-0 flex-1 flex-col'
                                                    }
                                                >
                                                    <span
                                                        className={
                                                            'truncate font-medium'
                                                        }
                                                    >
                                                        {user.name}
                                                    </span>
                                                    <span
                                                        className={
                                                            'text-hint text-muted-foreground truncate'
                                                        }
                                                    >
                                                        {user.email}
                                                    </span>
                                                </span>
                                                {isGuest ? (
                                                    <Badge variant={'outline'}>
                                                        <Trans>Guest</Trans>
                                                    </Badge>
                                                ) : (
                                                    <IconCheck
                                                        aria-hidden
                                                        className={
                                                            field.value ===
                                                            String(user.id)
                                                                ? 'opacity-100'
                                                                : 'opacity-0'
                                                        }
                                                    />
                                                )}
                                            </CommandItem>
                                        )
                                    })}
                                    {showCreate && (
                                        <CommandItem
                                            value={CREATE}
                                            onSelect={() => {
                                                setDraft(asDraft(term))
                                                setAdding(true)
                                                setOpen(false)
                                            }}
                                        >
                                            <IconUserPlus
                                                aria-hidden
                                                stroke={1.8}
                                                className={'mx-0.5'}
                                            />
                                            <span
                                                className={'min-w-0 truncate'}
                                            >
                                                {term ? (
                                                    <Trans>
                                                        Create user{' '}
                                                        <bdi
                                                            className={
                                                                'font-medium'
                                                            }
                                                        >
                                                            {term}
                                                        </bdi>
                                                    </Trans>
                                                ) : (
                                                    <Trans>Create user</Trans>
                                                )}
                                            </span>
                                        </CommandItem>
                                    )}
                                </CommandList>
                            </Command>
                        </PopoverContent>
                    </Popover>
                    <FormMessage />
                    {draft && (
                        <UserFormDialog
                            user={adding ? 'new' : null}
                            initial={draft}
                            currentUserId={me?.id}
                            onCreated={pick}
                            close={() => setAdding(false)}
                            refresh={() =>
                                queryClient.invalidateQueries({
                                    queryKey: userQueries.all(),
                                })
                            }
                        />
                    )}
                </FormItem>
            )}
        />
    )
}

export default UserPicker
