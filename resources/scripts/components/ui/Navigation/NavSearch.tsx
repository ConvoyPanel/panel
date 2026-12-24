import { Trans, useLingui } from '@lingui/react/macro'
import { IconCommand, IconSearch } from '@tabler/icons-react'
import { Suspense, lazy, useEffect, useState } from 'react'

import { whenIdle } from '@/lib/when-idle.ts'

import type { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'

const loadDialog = () => import('./NavSearchDialog.tsx')
const NavSearchDialog = lazy(loadDialog)

interface Props {
    nav: SidebarNav
}

const isEditableTarget = (target: EventTarget | null) => {
    if (!(target instanceof HTMLElement)) {
        return false
    }

    return (
        target.isContentEditable ||
        target.tagName === 'INPUT' ||
        target.tagName === 'TEXTAREA' ||
        target.tagName === 'SELECT'
    )
}

const NavSearch = ({ nav }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const [activated, setActivated] = useState(false)

    const openSearch = () => {
        setActivated(true)
        setOpen(true)
    }

    // Mounted before it is first asked for, so it opens at once and animates.
    // Only once it's here: mounting a script that didn't load would replace the
    // page with an error.
    useEffect(
        () =>
            whenIdle(() => {
                loadDialog().then(
                    () => setActivated(true),
                    () => {}
                )
            }),
        []
    )

    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            const isCommandK =
                event.key.toLowerCase() === 'k' &&
                (event.metaKey || event.ctrlKey)
            const isSlash = event.key === '/' && !isEditableTarget(event.target)

            if (!isCommandK && !isSlash) {
                return
            }

            event.preventDefault()
            setActivated(true)
            setOpen(value => !value)
        }

        document.addEventListener('keydown', onKeyDown)

        return () => document.removeEventListener('keydown', onKeyDown)
    }, [])

    return (
        <>
            {/*
             * The top bar's search: 220 by 32, white with the 20% edge, the
             * secondary "Search" label and the shortcut in faint. A field-like
             * trigger, not a Button: it opens the command palette. The ⌘ is
             * an icon because Geist's latin subset maps U+2318 to a "no
             * glyph" placeholder instead of leaving it to a fallback font.
             */}
            <button
                type='button'
                aria-label={t`Search`}
                aria-keyshortcuts='Meta+K Control+K'
                onClick={openSearch}
                className='bg-background hover:bg-hover text-faint shadow-card focus-visible:shadow-focus hidden h-8 w-44 items-center gap-2 rounded-[7px] px-2.5 text-left transition-colors outline-none md:flex lg:w-[220px]'
            >
                <IconSearch
                    aria-hidden
                    className='size-[15px] shrink-0'
                    stroke={2}
                />
                <span className='text-muted-foreground min-w-0 flex-1 truncate'>
                    <Trans>Search</Trans>
                </span>
                <kbd className='text-hint flex items-center font-sans'>
                    <IconCommand aria-hidden className='size-3' stroke={2} />K
                </kbd>
            </button>

            {/* No room for the field on a phone. */}
            <button
                type='button'
                aria-label={t`Search`}
                onClick={openSearch}
                className='text-muted-foreground hover:text-foreground focus-visible:shadow-focus relative grid size-8 shrink-0 place-items-center rounded-[7px] outline-none after:absolute after:-inset-1.5 md:hidden'
            >
                <IconSearch aria-hidden className='size-5' stroke={1.75} />
            </button>

            {activated ? (
                <Suspense fallback={null}>
                    <NavSearchDialog
                        nav={nav}
                        open={open}
                        onOpenChange={setOpen}
                    />
                </Suspense>
            ) : null}
        </>
    )
}

export default NavSearch
