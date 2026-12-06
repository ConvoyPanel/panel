import { logout } from '@/features/auth/api.ts'
import { currentUserQueries, useUser } from '@/features/auth/api.ts'
import { identityQueries } from '@/features/auth/identity/api.ts'
import { useTheme } from '@/providers/theme-provider.tsx'
import { cn } from '@/utils'
import { useQueryClient } from '@tanstack/react-query'
import { Link, useLocation, useRouter } from '@tanstack/react-router'

import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

const AccountMenu = () => {
    const { theme, setTheme } = useTheme()
    const { data: user } = useUser()
    const queryClient = useQueryClient()

    const { navigate } = useRouter()
    const pathname = useLocation({ select: location => location.pathname })
    const isAdminArea = pathname.startsWith('/admin')

    const signout = async () => {
        await logout()
        // Identity confirmation lives in the session the logout just destroyed;
        // drop the cached answer with the rest of the session's state.
        queryClient.removeQueries({ queryKey: identityQueries.all() })
        queryClient.removeQueries({ queryKey: currentUserQueries.all() })
        await navigate({ to: '/auth/login' })
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                {/* The avatar is the button: a 32px circle with its tint's own
                    colour as a 20% inner ring, no outline around it. */}
                <button
                    type='button'
                    className='focus-visible:shadow-focus rounded-full outline-none'
                    aria-label={'Open account menu'}
                >
                    <UserAvatar
                        name={user?.name}
                        src={user?.avatarUrl}
                        className={
                            'size-8 text-sm ring-1 ring-current/20 ring-inset'
                        }
                    />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='end' className={'w-60'}>
                <DropdownMenuGroup>
                    <DropdownMenuLabel className={'truncate'}>
                        {user?.name}
                    </DropdownMenuLabel>
                    <p
                        className={
                            'text-muted-foreground -mt-1 mb-1 truncate px-1.5 text-xs'
                        }
                    >
                        {user?.email}
                    </p>
                </DropdownMenuGroup>
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild>
                    <Link to='/account'>Account settings</Link>
                </DropdownMenuItem>
                {(user?.adminPermissions?.length ?? 0) > 0 ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuGroup>
                            <DropdownMenuLabel className='text-muted-foreground text-xs font-medium'>
                                Workspace
                            </DropdownMenuLabel>
                            <DropdownMenuItem
                                asChild
                                className={cn(
                                    !isAdminArea &&
                                        'bg-accent text-accent-foreground'
                                )}
                            >
                                <Link
                                    to='/'
                                    aria-current={
                                        !isAdminArea ? 'page' : undefined
                                    }
                                >
                                    <span className='min-w-0 flex-1 truncate'>
                                        Client area
                                    </span>
                                    {!isAdminArea ? (
                                        <span className='text-muted-foreground ml-auto text-xs'>
                                            Current
                                        </span>
                                    ) : null}
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                asChild
                                className={cn(
                                    isAdminArea &&
                                        'bg-accent text-accent-foreground'
                                )}
                            >
                                <Link
                                    to='/admin'
                                    aria-current={
                                        isAdminArea ? 'page' : undefined
                                    }
                                >
                                    <span className='min-w-0 flex-1 truncate'>
                                        Admin console
                                    </span>
                                    {isAdminArea ? (
                                        <span className='text-muted-foreground ml-auto text-xs'>
                                            Current
                                        </span>
                                    ) : null}
                                </Link>
                            </DropdownMenuItem>
                        </DropdownMenuGroup>
                    </>
                ) : null}
                <DropdownMenuSeparator />
                <DropdownMenuSub>
                    <DropdownMenuSubTrigger>
                        <span className={'flex-1'}>Theme</span>
                        <span
                            className={
                                'text-muted-foreground text-xs capitalize'
                            }
                        >
                            {theme}
                        </span>
                    </DropdownMenuSubTrigger>
                    <DropdownMenuSubContent>
                        <DropdownMenuRadioGroup
                            value={theme}
                            onValueChange={setTheme}
                        >
                            <DropdownMenuRadioItem value={'light'}>
                                Light
                            </DropdownMenuRadioItem>
                            <DropdownMenuRadioItem value={'dark'}>
                                Dark
                            </DropdownMenuRadioItem>
                            <DropdownMenuRadioItem value={'system'}>
                                System
                            </DropdownMenuRadioItem>
                        </DropdownMenuRadioGroup>
                    </DropdownMenuSubContent>
                </DropdownMenuSub>
                <DropdownMenuSeparator />
                <DropdownMenuItem onClick={signout}>Sign out</DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    )
}

export default AccountMenu
