import { getUsers, useUser } from '@/features/users/api.ts'
import { AdminUser } from '@/types/admin/user.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import { IconCheck } from '@tabler/icons-react'
import { useInfiniteQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useWatch } from 'react-hook-form'

import { Badge } from '@/components/ui/Badge.tsx'
import {
    Command,
    CommandEmpty,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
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
import { useHoldDialogDismiss } from '@/components/ui/ResponsiveDialog'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

import PickerTrigger from './PickerTrigger'

const PER_PAGE = 25

/**
 * The server's owner, shown by avatar and name (Components board, "Owner").
 * A guest can't own a server (OwnerIsNotAGuest), so guests are listed but
 * can't be picked.
 */
const UserPicker = ({ label }: { label?: string }) => {
    const { t } = useLingui()
    const value = useWatch({ name: 'userId' })
    const [open, setOpen] = useState(false)
    const [query, setQuery] = useState('')
    const [debouncedQuery] = useDebouncedValue(query, 250)
    // The row that was clicked, so the trigger shows it at once rather than
    // waiting on the user's own record.
    const [picked, setPicked] = useState<AdminUser | null>(null)

    useHoldDialogDismiss(open)

    const id = value ? Number(value) : null
    const { data: fetched } = useUser(picked?.id === id ? null : id)
    const selected = picked?.id === id ? picked : fetched

    const { data, fetchNextPage, hasNextPage, isFetchingNextPage, isLoading } =
        useInfiniteQuery({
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
            enabled: open,
        })

    const users = data?.pages.flatMap(page => page.items) ?? []

    return (
        <FormField
            name={'userId'}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>{label ?? t`Owner`}</FormLabel>
                    <Popover
                        open={open}
                        onOpenChange={next => {
                            setOpen(next)
                            if (!next) setQuery('')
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
                            <Command shouldFilter={false}>
                                <CommandInput
                                    value={query}
                                    onValueChange={setQuery}
                                    placeholder={t`Search users`}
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
                                    {!isLoading && (
                                        <CommandEmpty>
                                            <Trans>No users found</Trans>
                                        </CommandEmpty>
                                    )}
                                    {users.map(user => {
                                        const isGuest = user.type === 'guest'

                                        return (
                                            <CommandItem
                                                key={user.id}
                                                value={String(user.id)}
                                                disabled={isGuest}
                                                onSelect={() => {
                                                    setPicked(user)
                                                    field.onChange(
                                                        String(user.id)
                                                    )
                                                    setOpen(false)
                                                }}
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
                                </CommandList>
                            </Command>
                        </PopoverContent>
                    </Popover>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default UserPicker
