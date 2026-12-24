import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import { cn } from '@/utils'
import { t } from '@lingui/core/macro'
import { IconChevronRight, IconX } from '@tabler/icons-react'
import { Link, type LinkProps } from '@tanstack/react-router'
import type { MouseEvent } from 'react'

import { TablerIcon } from '@/lib/tabler.ts'

import { Button } from '@/components/ui/Button'

/** The icon tile's tint: a failure, a capacity warning, or news. */
type ItemTone = 'danger' | 'warning' | 'info'

export interface AttentionItem {
    id: string
    tone: ItemTone
    icon: TablerIcon
    /** A name in it goes through `isolate()`. */
    title: string
    /** One line of fact under the title. */
    detail?: string
    action?:
        | {
              label: string
              link: LinkProps
              /** What the page asks for. A role without it gets no link. */
              permission?: AdminPermission
          }
        | { label: string; onClick: () => void }
        /** The docs, for what's fixed outside of the panel. */
        | { label: string; href: string }
    /** An update can be put off. A problem stays until it is fixed. */
    onDismiss?: () => void
}

const toneClass: Record<ItemTone, string> = {
    danger: 'bg-danger-tint text-danger-text',
    warning: 'bg-warning-tint text-warning-text',
    info: 'bg-info-tint text-info-text',
}

/**
 * The row goes with its button, which would leave a keyboard at the top of the
 * page. The next Dismiss takes over, or the one before, or the card itself.
 */
const moveFocusOn = (button: HTMLElement) => {
    const buttons = [
        ...(button
            .closest('ul')
            ?.querySelectorAll<HTMLElement>('[data-dismiss]') ?? []),
    ]
    const index = buttons.indexOf(button)
    const next =
        buttons[index + 1] ??
        buttons[index - 1] ??
        button.closest<HTMLElement>('[data-slot="card"]')

    next?.focus()
}

/**
 * A tinted icon tile, the title and one line, and a 28px outline action
 * (Dashboard board): 10px round the row, 12px on the left so the tile lines
 * up with the tray's title.
 *
 * On a phone the button would take the room of the name that says what the
 * row is about. There the whole row is the link, and the text wraps.
 */
const AttentionRow = ({ item }: { item: AttentionItem }) => {
    const { title, detail, action, onDismiss } = item
    const Icon = item.icon
    const link = action && 'link' in action ? action : null
    const canOpen =
        useAdminPermission(link?.permission ?? 'overview.read') && !!link

    const dismiss = (event: MouseEvent<HTMLElement>) => {
        moveFocusOn(event.currentTarget)
        onDismiss?.()
    }

    return (
        <li
            className={
                'relative flex min-w-0 items-center gap-3 py-2.5 pr-2.5 pl-3'
            }
        >
            <span
                aria-hidden
                className={cn(
                    'grid size-7 shrink-0 place-items-center rounded-[7px] max-sm:self-start',
                    toneClass[item.tone]
                )}
            >
                <Icon className={'size-[15px]'} stroke={2} />
            </span>
            <span className={'flex min-w-0 flex-1 flex-col'}>
                {canOpen && (
                    <Link
                        {...link.link}
                        className={
                            'text-foreground focus-visible:after:ring-ring static font-medium wrap-anywhere outline-none after:absolute after:inset-0 focus-visible:after:ring-2 focus-visible:after:ring-inset sm:hidden'
                        }
                    >
                        {title}
                    </Link>
                )}
                <span
                    className={cn(
                        'text-foreground font-medium wrap-anywhere sm:line-clamp-2',
                        canOpen && 'max-sm:hidden'
                    )}
                    title={title}
                >
                    {title}
                </span>
                {detail && (
                    <span
                        className={
                            'text-hint text-muted-foreground wrap-anywhere sm:line-clamp-2'
                        }
                    >
                        {detail}
                    </span>
                )}
            </span>
            <span className={'flex shrink-0 items-center gap-1'}>
                {canOpen && (
                    <>
                        <Button
                            asChild
                            variant={'outline'}
                            size={'sm'}
                            className={'max-sm:hidden'}
                        >
                            <Link {...link.link}>{link.label}</Link>
                        </Button>
                        <IconChevronRight
                            aria-hidden
                            className={
                                'text-placeholder size-4 sm:hidden rtl:-scale-x-100'
                            }
                        />
                    </>
                )}
                {action && 'href' in action && (
                    <Button asChild variant={'outline'} size={'sm'}>
                        <a
                            href={action.href}
                            target={'_blank'}
                            rel={'noreferrer'}
                        >
                            {action.label}
                        </a>
                    </Button>
                )}
                {action && 'onClick' in action && (
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        onClick={action.onClick}
                    >
                        {action.label}
                    </Button>
                )}
                {onDismiss && (
                    <Button
                        data-dismiss
                        variant={'ghost'}
                        size={'icon-sm'}
                        // Over the row's link on a phone.
                        className={'relative -mr-1'}
                        aria-label={t`Dismiss: ${title}`}
                        title={t`Dismiss`}
                        onClick={dismiss}
                    >
                        <IconX />
                    </Button>
                )}
            </span>
        </li>
    )
}

export default AttentionRow
