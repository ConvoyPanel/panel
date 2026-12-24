import { createContext, useContext, useLayoutEffect, useState } from 'react'
import { flushSync } from 'react-dom'

import { startViewTransition } from '@/lib/view-transitions.ts'

type Theme = 'dark' | 'light' | 'system'

type ThemeProviderProps = {
    children: React.ReactNode
    defaultTheme?: Theme
    storageKey?: string
}

type ThemeProviderState = {
    theme: Theme
    setTheme: (theme: Theme) => void
}

const initialState: ThemeProviderState = {
    theme: 'system',
    setTheme: () => null,
}

const ThemeProviderContext = createContext<ThemeProviderState>(initialState)

export function ThemeProvider({
    children,
    defaultTheme = 'system',
    storageKey = 'vite-ui-theme',
    ...props
}: ThemeProviderProps) {
    const [theme, setTheme] = useState<Theme>(
        () => (localStorage.getItem(storageKey) as Theme) || defaultTheme
    )

    // The head of app.blade.php sets the class for the first paint, the same
    // way, and the color of the browser's bars. A layout effect, so the class is on <html> by the time the render that
    // changed the theme returns: the theme switch below snapshots the page
    // right after it.
    useLayoutEffect(() => {
        const root = window.document.documentElement
        const systemDark = window.matchMedia('(prefers-color-scheme: dark)')

        const apply = () => {
            const dark =
                theme === 'system' ? systemDark.matches : theme === 'dark'

            root.classList.toggle('dark', dark)
            root.classList.toggle('light', !dark)
            document
                .querySelector('meta[name=theme-color]')
                ?.setAttribute(
                    'content',
                    getComputedStyle(root).getPropertyValue('--background')
                )
        }

        apply()

        if (theme !== 'system') return

        systemDark.addEventListener('change', apply)

        return () => systemDark.removeEventListener('change', apply)
    }, [theme])

    const value = {
        theme,
        setTheme: (theme: Theme) => {
            localStorage.setItem(storageKey, theme)

            // Crossfade to the new theme where the browser can.
            if (
                !startViewTransition('theme', () =>
                    flushSync(() => setTheme(theme))
                )
            ) {
                setTheme(theme)
            }
        },
    }

    return (
        <ThemeProviderContext.Provider {...props} value={value}>
            {children}
        </ThemeProviderContext.Provider>
    )
}

export const useTheme = () => {
    const context = useContext(ThemeProviderContext)

    if (context === undefined)
        throw new Error('useTheme must be used within a ThemeProvider')

    return context
}
