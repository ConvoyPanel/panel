import { useTheme } from '@/providers/theme-provider'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconMoon, IconSun } from '@tabler/icons-react'

import { Button, ButtonProps } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'

interface Props {
    variant?: ButtonProps['variant']
    /** `icon-sm` for a 28px toggle, as under the auth card. */
    size?: Extract<ButtonProps['size'], 'icon' | 'icon-sm'>
    className?: string
}

const themes = [
    { value: 'light', label: msg`Light` },
    { value: 'dark', label: msg`Dark` },
    { value: 'system', label: msg`System` },
] as const

const ThemeToggle = ({
    variant = 'outline',
    size = 'icon',
    className,
}: Props) => {
    const { i18n } = useLingui()
    const { theme, setTheme } = useTheme()

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant={variant} size={size} className={className}>
                    <IconSun className='size-4 scale-100 rotate-0 transition-transform motion-reduce:transition-none dark:scale-0 dark:-rotate-90' />
                    <IconMoon className='absolute size-4 scale-0 rotate-90 transition-transform motion-reduce:transition-none dark:scale-100 dark:rotate-0' />
                    <span className='sr-only'>
                        <Trans>Theme</Trans>
                    </span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='end' className='min-w-36'>
                <DropdownMenuRadioGroup
                    value={theme}
                    onValueChange={value => setTheme(value)}
                >
                    {themes.map(({ value, label }) => (
                        <DropdownMenuRadioItem key={value} value={value}>
                            {i18n._(label)}
                        </DropdownMenuRadioItem>
                    ))}
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    )
}

export default ThemeToggle
