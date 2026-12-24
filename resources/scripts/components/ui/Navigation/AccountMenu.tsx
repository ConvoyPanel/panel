import { logout } from '@/features/auth/api.ts'
import { currentUserQueries, useUser } from '@/features/auth/api.ts'
import { identityQueries } from '@/features/auth/identity/api.ts'
import { useTheme } from '@/providers/theme-provider.tsx'
import { cn } from '@/utils'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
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

/**
 * The workspace being viewed keeps the menu's own highlight, the one a row
 * takes under the pointer, so it reads as a row and not as a selected chip.
 */
const currentWorkspace = 'bg-foreground/7'

const themeLabels = {
    light: msg`Light`,
    dark: msg`Dark`,
    system: msg`System`,
}

const AccountMenu = () => {
    const { t, i18n } = useLingui()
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
                    color as a 20% inner ring, no outline around it. */}
                <button
                    type='button'
                    className='focus-visible:shadow-focus focus-visible:hover:shadow-focus rounded-full transition-shadow outline-none hover:shadow-[0_0_0_3px_var(--hover)]'
                    aria-label={t`Open account menu`}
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
                {/* Who is signed in: the name in ink at the rows' 14px, the
                    address under it, both on the rows' 10px inset. */}
                <DropdownMenuGroup>
                    <DropdownMenuLabel
                        className={'text-foreground truncate pb-0 text-sm'}
                    >
                        {user?.name}
                    </DropdownMenuLabel>
                    <p
                        className={
                            'text-hint text-muted-foreground truncate px-2.5 pb-1.5'
                        }
                    >
                        {user?.email}
                    </p>
                </DropdownMenuGroup>
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild>
                    <Link to='/account'>
                        <Trans>Account settings</Trans>
                    </Link>
                </DropdownMenuItem>
                {(user?.adminPermissions?.length ?? 0) > 0 ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuGroup>
                            <DropdownMenuLabel>
                                <Trans>Workspace</Trans>
                            </DropdownMenuLabel>
                            <DropdownMenuItem
                                asChild
                                className={cn(!isAdminArea && currentWorkspace)}
                            >
                                <Link
                                    to='/'
                                    aria-current={
                                        !isAdminArea ? 'page' : undefined
                                    }
                                >
                                    <span className='min-w-0 flex-1 truncate'>
                                        <Trans>Customer area</Trans>
                                    </span>
                                    {!isAdminArea ? (
                                        <span className='text-meta text-muted-foreground ml-auto'>
                                            <Trans>Current</Trans>
                                        </span>
                                    ) : null}
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                asChild
                                className={cn(isAdminArea && currentWorkspace)}
                            >
                                <Link
                                    to='/admin'
                                    aria-current={
                                        isAdminArea ? 'page' : undefined
                                    }
                                >
                                    <span className='min-w-0 flex-1 truncate'>
                                        <Trans>Admin console</Trans>
                                    </span>
                                    {isAdminArea ? (
                                        <span className='text-meta text-muted-foreground ml-auto'>
                                            <Trans>Current</Trans>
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
                        <span className={'flex-1'}>
                            <Trans>Theme</Trans>
                        </span>
                        <span className={'text-meta text-muted-foreground'}>
                            {i18n._(themeLabels[theme])}
                        </span>
                    </DropdownMenuSubTrigger>
                    <DropdownMenuSubContent>
                        <DropdownMenuRadioGroup
                            value={theme}
                            onValueChange={setTheme}
                        >
                            <DropdownMenuRadioItem value={'light'}>
                                <Trans>Light</Trans>
                            </DropdownMenuRadioItem>
                            <DropdownMenuRadioItem value={'dark'}>
                                <Trans>Dark</Trans>
                            </DropdownMenuRadioItem>
                            <DropdownMenuRadioItem value={'system'}>
                                <Trans>System</Trans>
                            </DropdownMenuRadioItem>
                        </DropdownMenuRadioGroup>
                    </DropdownMenuSubContent>
                </DropdownMenuSub>
                <DropdownMenuSeparator />
                <DropdownMenuItem onClick={signout}>
                    <Trans>Sign out</Trans>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    )
}

export default AccountMenu
