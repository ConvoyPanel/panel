import useDelayedLoading from '@/hooks/use-delayed-loading.ts'
import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import {
    KeyboardEvent,
    ReactNode,
    useCallback,
    useEffect,
    useId,
    useRef,
} from 'react'
import { createPortal } from 'react-dom'

import { Button } from '@/components/ui/Button'
import {
    OverlayPresence,
    RootOpenProvider,
} from '@/components/ui/Dialog/held-content.tsx'
import { useTriggerMorph } from '@/components/ui/Dialog/trigger-morph.ts'

import type { ConfirmDialogButtonProps } from './ConfirmDialog.types.ts'

/*
 * A quick yes or no that grows out of the button that asked (the Motion
 * board's "Dialog from its trigger"). The morph itself is
 * `Dialog/trigger-morph.ts`, shared with `DialogContent placement='trigger'`:
 * the button grows into a 256px dialog card centered on it and 14px above it,
 * and closing runs the same path back into the button.
 *
 * Cancel, the scrim, Escape and scrolling the button away all answer "no".
 * Focus goes to the card rather than to a button in it, so Enter can't confirm
 * by accident; Tab reaches Cancel, then the confirming button.
 *
 * `useConfirmationStore().confirm()` picks this or the centered `ConfirmDialog`
 * (see `ConfirmOptions.placement`).
 */

const CARD_WIDTH = 256

export interface TriggerConfirmProps {
    /** The button the card grows out of. Hidden while the card stands in. */
    trigger: HTMLElement
    open: boolean
    title: ReactNode
    /** One short line. Anything longer belongs in the centered dialog. */
    description?: ReactNode
    confirmText?: string
    /** `variant: 'destructive'` turns the confirming label red. */
    confirmButton?: ConfirmDialogButtonProps
    isPending?: boolean
    /** Why the confirmed action failed. */
    error?: string | null
    onConfirm: () => void
    onCancel: () => void
}

const TriggerConfirm = ({
    trigger,
    open,
    title,
    description,
    confirmText,
    confirmButton,
    isPending = false,
    error,
    onConfirm,
    onCancel,
}: TriggerConfirmProps) => {
    const { t } = useLingui()
    const titleId = useId()
    const descriptionId = useId()
    const cancelRef = useRef<HTMLButtonElement>(null)
    const confirmRef = useRef<HTMLButtonElement>(null)
    // Cancel does nothing while the action runs, as in `ConfirmDialog`.
    const isSlow = useDelayedLoading(isPending)

    const returnFocus = useCallback(
        (fromCard: boolean) => {
            if (trigger.isConnected && fromCard) {
                trigger.focus({ preventScroll: true })
            }
        },
        [trigger]
    )

    const morph = useTriggerMorph({
        trigger,
        open,
        minWidth: CARD_WIDTH,
        onFinish: returnFocus,
    })
    const { phase, styles } = morph

    useEffect(() => {
        if (phase === 'open') {
            morph.boxRef.current?.focus({ preventScroll: true })
        }
    }, [phase, morph.boxRef])

    // Escape answers "no". So does scrolling the button out from under the
    // card, or resizing the window: the card closes back into the button
    // wherever it now is, rather than following it.
    useEffect(() => {
        if (phase !== 'open') return

        const anchor = trigger.getBoundingClientRect()

        const onKeyDown = (event: globalThis.KeyboardEvent) => {
            if (event.key !== 'Escape') return

            event.preventDefault()
            event.stopPropagation()
            onCancel()
        }

        const onScroll = () => {
            const now = trigger.getBoundingClientRect()

            if (
                Math.abs(now.top - anchor.top) > 2 ||
                Math.abs(now.left - anchor.left) > 2
            ) {
                onCancel()
            }
        }

        document.addEventListener('keydown', onKeyDown, true)
        window.addEventListener('scroll', onScroll, {
            capture: true,
            passive: true,
        })
        window.addEventListener('resize', onCancel)

        return () => {
            document.removeEventListener('keydown', onKeyDown, true)
            window.removeEventListener('scroll', onScroll, { capture: true })
            window.removeEventListener('resize', onCancel)
        }
    }, [phase, trigger, onCancel])

    // Tab goes round the card's buttons and stays inside it.
    const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        if (event.key !== 'Tab') return

        event.preventDefault()

        const buttons = [cancelRef.current, confirmRef.current].filter(
            button => button !== null && !button.disabled
        )
        const focused = buttons.findIndex(
            button => button === document.activeElement
        )
        const next = event.shiftKey
            ? focused > 0
                ? focused - 1
                : buttons.length - 1
            : (focused + 1) % buttons.length

        buttons[next]?.focus()
    }

    if (phase === 'done') return null

    const {
        variant,
        className: confirmClassName,
        ...confirmProps
    } = confirmButton ?? {}

    return createPortal(
        <RootOpenProvider value={open}>
            <OverlayPresence />
            <div
                aria-hidden={'true'}
                data-slot={'trigger-confirm-scrim'}
                className={'fixed inset-0 z-50 bg-black/6 dark:bg-black/30'}
                style={styles.scrim}
                onClick={onCancel}
            />
            <div
                ref={morph.boxRef}
                role={'alertdialog'}
                aria-modal={'true'}
                aria-labelledby={titleId}
                aria-describedby={description ? descriptionId : undefined}
                tabIndex={-1}
                data-slot={'trigger-confirm'}
                className={
                    'text-popover-foreground fixed top-0 left-0 z-50 overflow-hidden text-sm outline-none'
                }
                style={styles.box}
                onKeyDown={onKeyDown}
            >
                <div
                    ref={morph.labelRef}
                    aria-hidden={'true'}
                    className={'absolute left-1/2'}
                    style={styles.label}
                />
                <div
                    ref={morph.contentRef}
                    // 14px over the title, 10px round the button, 12px
                    // between the two (Motion board).
                    className={
                        'absolute left-1/2 flex flex-col gap-3 px-2.5 pt-3.5 pb-2.5'
                    }
                    style={styles.content}
                >
                    <div className={'flex flex-col gap-0.5 px-1.5'}>
                        <h2
                            id={titleId}
                            className={
                                'text-foreground text-sm font-medium text-pretty'
                            }
                        >
                            {title}
                        </h2>
                        {description && (
                            <div
                                id={descriptionId}
                                className={
                                    'text-hint text-muted-foreground text-pretty tabular-nums'
                                }
                            >
                                {description}
                            </div>
                        )}
                        {error && (
                            <p
                                role={'alert'}
                                className={
                                    'text-hint text-danger-text mt-1 text-pretty'
                                }
                            >
                                {error}
                            </p>
                        )}
                    </div>
                    {/* Two halves of the card. A longer label takes more of
                        the row, and one that needs all of it goes on top. */}
                    <div className={'flex flex-wrap-reverse gap-1.5'}>
                        <Button
                            ref={cancelRef}
                            variant={'ghost'}
                            size={'lg'}
                            className={
                                'text-muted-foreground hover:text-foreground flex-1'
                            }
                            disabled={isSlow}
                            onClick={onCancel}
                        >
                            {t`Cancel`}
                        </Button>
                        <Button
                            ref={confirmRef}
                            {...confirmProps}
                            variant={'ghost'}
                            size={'lg'}
                            className={cn(
                                'bg-hover hover:bg-foreground/8 flex-1',
                                variant === 'destructive'
                                    ? 'text-danger-text hover:text-danger-text'
                                    : 'text-foreground hover:text-foreground',
                                confirmClassName
                            )}
                            loading={isPending}
                            onClick={onConfirm}
                        >
                            {confirmText ?? t`Confirm`}
                        </Button>
                    </div>
                </div>
            </div>
        </RootOpenProvider>,
        document.body
    )
}

export default TriggerConfirm
