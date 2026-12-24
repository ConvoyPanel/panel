import { Trans } from '@lingui/react/macro'
import type { ComponentProps, ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogTitle,
} from '@/components/ui/Dialog'

import { Command } from '.'

// Base UI's Root children also accept a render function; this dialog only ever
// takes plain nodes, so narrow rather than thread the function form through.
type CommandDialogProps = Omit<ComponentProps<typeof Dialog>, 'children'> & {
    children?: ReactNode
    /** False for a list that is filtered before it gets here. */
    shouldFilter?: boolean
}

/**
 * The command bar (Frost board): glass, radius 16 with a 6px inset, held near
 * the top so the list grows downwards. The search row's hairline stops 4px
 * short of each side, and rows are 40px with a 10px radius so a 24px icon
 * tile fits. A phone gives it the whole screen, with Cancel at the end of the
 * search row, since there is no page left to tap. The scrim is a light frost
 * rather than the dialogs' gray: the bar is a quick look, not a task that takes
 * over the page.
 */
const CommandDialog = ({
    children,
    shouldFilter,
    ...props
}: CommandDialogProps) => {
    return (
        <Dialog {...props}>
            <DialogContent
                placement={'top'}
                surface={'glass'}
                showCloseButton={false}
                backdropClassName={
                    'bg-[rgb(250_250_251/0.3)] backdrop-blur-[2px] dark:bg-black/30'
                }
                className={
                    'max-sm:bg-popover overflow-hidden max-sm:inset-0 max-sm:h-dvh max-sm:max-h-none max-sm:max-w-none max-sm:translate-x-0 max-sm:grid-rows-[minmax(0,1fr)] max-sm:rounded-none max-sm:pt-[max(6px,var(--safe-top))] max-sm:shadow-none'
                }
            >
                <DialogTitle className='sr-only'>
                    <Trans>Command menu</Trans>
                </DialogTitle>
                <Command
                    shouldFilter={shouldFilter}
                    className={
                        '[&_[data-slot=command-input-wrapper]]:mb-1 [&_[data-slot=command-input-wrapper]]:px-2.5 [&_[data-slot=command-input-wrapper]]:after:inset-x-1 max-sm:[&_[data-slot=command-input-wrapper]]:h-12 max-sm:[&_[data-slot=command-input-wrapper]]:pr-22 [&_[data-slot=command-item]]:min-h-10 [&_[data-slot=command-item]]:rounded-[10px] [&_[data-slot=command-item]]:py-1 pointer-coarse:[&_[data-slot=command-item]]:min-h-11 [&_[data-slot=command-list]]:p-0 max-sm:[&_[data-slot=command-list]]:max-h-none max-sm:[&_[data-slot=command-list]]:flex-1 max-sm:[&_[data-slot=command-list]]:pb-[var(--safe-bottom)]'
                    }
                >
                    {children}
                </Command>
                <DialogClose
                    render={
                        <Button
                            variant={'ghost'}
                            className={
                                'absolute top-[max(6px,var(--safe-top))] right-1.5 h-12 sm:hidden'
                            }
                        >
                            <Trans>Cancel</Trans>
                        </Button>
                    }
                />
            </DialogContent>
        </Dialog>
    )
}

export default CommandDialog
