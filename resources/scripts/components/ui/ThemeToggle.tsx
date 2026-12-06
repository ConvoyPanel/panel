import { useTheme } from '@/providers/theme-provider'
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
}

const themes = ['light', 'dark', 'system'] as const

const ThemeToggle = ({ variant = 'outline' }: Props) => {
    const { theme, setTheme } = useTheme()

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant={variant} size='icon'>
                    <IconSun className='size-4 scale-100 rotate-0 transition-transform motion-reduce:transition-none dark:scale-0 dark:-rotate-90' />
                    <IconMoon className='absolute size-4 scale-0 rotate-90 transition-transform motion-reduce:transition-none dark:scale-100 dark:rotate-0' />
                    <span className='sr-only'>Theme</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='end' className='min-w-36'>
                <DropdownMenuRadioGroup
                    value={theme}
                    onValueChange={value => setTheme(value)}
                >
                    {themes.map(value => (
                        <DropdownMenuRadioItem
                            key={value}
                            value={value}
                            className='capitalize'
                        >
                            {value}
                        </DropdownMenuRadioItem>
                    ))}
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    )
}

export default ThemeToggle
