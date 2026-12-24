import {
    type PowerAction,
    sendPowerCommand,
    useServer,
} from '@/features/servers/detail/api.ts'
import { mustStayOff } from '@/features/servers/lifecycle.ts'
import useClipboard from '@/hooks/use-clipboard.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import {
    IconArrowLeft,
    IconAspectRatio,
    IconClipboardText,
    IconCopy,
    IconDeviceDesktop,
    IconKeyboard,
    IconMaximize,
    IconMinimize,
    IconPlayerPlay,
    IconRefresh,
    IconTerminal2,
    IconZoomIn,
} from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { ReactNode, useEffect, useRef, useState } from 'react'

import { Button, buttonVariants } from '@/components/ui/Button'
import Spinner from '@/components/ui/Spinner.tsx'
import { toast } from '@/components/ui/Toast'
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

import KeyBar from './KeyBar.tsx'
import SoftKeyboard from './SoftKeyboard.tsx'
import {
    type ConsoleType,
    type DisplayConsole,
    enableDisplayConsole,
    useDisplayConsole,
} from './api'
import { type Failure, refusedByPanel } from './diagnosis.ts'
import { typeText } from './display-keys.ts'
import useConnection from './use-connection.ts'
import useConsoleType from './use-console-type.ts'
import useDisplay from './use-display.ts'
import useFullscreen from './use-fullscreen.ts'
import useKeyboardRoom, { openKeyboard } from './use-keyboard-room.ts'
import useReadiness, { type Readiness } from './use-readiness.ts'
import useTerminal from './use-terminal.ts'
import useTouchKeys from './use-touch-keys.ts'
import useTouchScreen from './use-touch-screen.ts'

/**
 * Keys the browser and the host OS swallow before RFB ever sees them.
 *
 * Super opens the host's launcher, Alt+Tab switches host windows, Ctrl+W closes
 * the tab, so a guest can never receive them from a real keyboard. These are
 * sent explicitly instead, by X11 keysym.
 *
 * Modifiers are held rather than tapped: pressing one sends a key-down and
 * nothing else, so the next ordinary keystroke arrives combined with it, just
 * as if the key were physically down.
 */
const modifierKeys = [
    { label: 'Ctrl', keysym: 0xffe3, code: 'ControlLeft' },
    { label: 'Alt', keysym: 0xffe9, code: 'AltLeft' },
    { label: 'Shift', keysym: 0xffe1, code: 'ShiftLeft' },
    { label: 'Super', keysym: 0xffeb, code: 'MetaLeft' },
] as const

/** Sent as a full press and release, with whatever modifiers are held. */
const tapKeys = [
    { label: 'Esc', keysym: 0xff1b, code: 'Escape' },
    { label: 'Tab', keysym: 0xff09, code: 'Tab' },
    ...Array.from({ length: 12 }, (_, index) => ({
        label: `F${index + 1}`,
        keysym: 0xffbe + index,
        code: `F${index + 1}`,
    })),
]

/** What a guest's keyboard buffer is given at once, at most. */
const typingLimit = 4096

/** The one action on the black stage. The page is dark whatever the theme is. */
const stageButton =
    'shrink-0 bg-zinc-100 text-zinc-950 shadow-none hover:bg-white hover:text-zinc-950'

/** A screen without a keyboard, so the console brings the keys it lacks. */
const isTouch = window.matchMedia('(pointer: coarse)').matches

const ConsoleView = ({
    serverUuid,
    type,
}: {
    serverUuid: string
    type: ConsoleType
}) => {
    const { data: server } = useServer(serverUuid)
    const { readiness, refusal } = useReadiness(serverUuid)
    const page = useRef<HTMLDivElement>(null)
    const target = useRef<HTMLDivElement>(null)
    const field = useRef<HTMLTextAreaElement>(null)
    // Held when the guest copies something but the browser refuses to write to
    // the clipboard without a gesture, so a button can finish the job.
    const [guestClipboard, setGuestClipboard] = useState('')
    const { terminal, isFilled, fill, reset } = useTerminal(
        target,
        type === 'xtermjs',
        isTouch
    )
    const { rfb, isConnected, hasShown, failure, reconnect } = useConnection({
        serverUuid,
        type,
        readiness,
        target,
        terminal,
        isTouch,
        onClipboard: text => {
            setGuestClipboard(text)
            navigator.clipboard?.writeText(text).catch(() => {})
        },
    })
    const [held, setHeld] = useState<string[]>([])
    const [fitDisplay, setFitDisplay] = useState(true)
    const [keysOpen, setKeysOpen] = useState(false)
    const [typing, setTyping] = useState<number | null>(null)
    const { isFullscreen, toggleFullscreen } = useFullscreen()
    const { copy } = useClipboard({ successMessage: t`Copied from the server` })
    useDisplay(rfb, target, fitDisplay)
    const touchKeys = useTouchKeys(isConnected ? terminal : null, rfb)
    useTouchScreen(target, terminal, isTouch, () => openKeyboard(field.current))
    useKeyboardRoom(page, isTouch)

    // A modifier left down would silently poison every later keystroke, and
    // nothing on screen would explain it.
    useEffect(() => {
        if (!isConnected) setHeld([])
    }, [isConnected])

    // Held down until pressed again, so the modifier composes with whatever is
    // typed on the real keyboard next.
    const toggleModifier = (key: (typeof modifierKeys)[number]) => {
        if (!rfb) return

        const down = !held.includes(key.label)
        rfb.sendKey(key.keysym, key.code, down)
        setHeld(current =>
            down
                ? [...current, key.label]
                : current.filter(label => label !== key.label)
        )
    }

    /**
     * The browser will only hand over the clipboard from a user gesture, and
     * may refuse outright, so a failed read is a normal outcome to explain
     * rather than an error to swallow.
     */
    const readClipboard = async () => {
        try {
            const text = await navigator.clipboard.readText()
            if (text) return text

            toast.add({ title: t`Your clipboard is empty`, type: 'error' })
        } catch {
            toast.add({
                title: t`The browser didn't share the clipboard`,
                description: window.isSecureContext
                    ? t`Allow the clipboard for this site, then try again.`
                    : t`Browsers only share it with a panel that is open over HTTPS.`,
                type: 'error',
            })
        }

        return null
    }

    const pasteText = async (text: string) => {
        if (terminal) {
            terminal.paste(text)
            terminal.focus()

            return
        }

        if (!rfb || typing !== null) return

        const { length } = [...text]
        if (length > typingLimit) {
            toast.add({
                title: t`The text is too long to type`,
                description: t`It has ${length} characters. Up to ${typingLimit} can be typed at once.`,
                type: 'error',
            })

            return
        }

        if (!isTouch) rfb.focus()
        setTyping(0)
        try {
            await typeText(rfb, text, setTyping)
        } finally {
            setTyping(null)
        }
    }

    const paste = async () => {
        const text = await readClipboard()
        if (text) await pasteText(text)
    }

    const fillWindow = () => {
        const size = isFilled ? reset() : fill()
        if (!size) return

        terminal?.input(`stty rows ${size.rows} cols ${size.cols}\r`)
        terminal?.focus()
    }

    const isDisplay = type === 'novnc'
    const isAway = !isConnected
    // What the guest last drew or printed is the most informative thing on the
    // screen, so what happened is said beside it rather than over it.
    const notice = isAway && (
        <Notice
            serverUuid={serverUuid}
            type={type}
            readiness={readiness}
            refusal={refusal}
            failure={failure}
            isBesideOutput={hasShown}
            onRetry={reconnect}
        />
    )

    return (
        <div
            ref={page}
            className={cn(
                'flex h-dvh min-h-0 flex-col bg-zinc-950 pb-(--safe-bottom) text-zinc-100',
                isTouch && 'fixed inset-x-0 top-0'
            )}
        >
            {/* The header shows the server's name, not a page title, so the
                page's heading is for assistive tech only. */}
            <h1 className='sr-only'>
                <Trans>Console</Trans>
            </h1>
            {/* Chrome lives above the guest, never on top of it. Every corner of
                a desktop guest belongs to something (the tray, the Start
                button, a menu bar), so an overlaid toolbar always covers a
                control someone is reaching for. */}
            <header className='flex h-12 shrink-0 items-center gap-3 border-b border-white/10 px-3'>
                <Link
                    to='/servers/$serverUuid'
                    params={{ serverUuid }}
                    aria-label={t`Back to server`}
                    className={buttonVariants({
                        variant: 'ghost',
                        size: 'icon',
                        className:
                            'text-zinc-300 hover:bg-zinc-900 hover:text-white',
                    })}
                >
                    <IconArrowLeft />
                </Link>
                <p className='min-w-0 flex-1 truncate text-sm font-medium'>
                    <bdi>{server?.name ?? t`Console`}</bdi>
                </p>
                <TypeSwitch serverUuid={serverUuid} type={type} />
                {/* The guest keeps the keyboard: a tool that took the focus
                    would get the next Enter meant for it. */}
                <div
                    className='flex items-center gap-1'
                    onMouseDown={event => event.preventDefault()}
                >
                    {typing !== null && (
                        <span
                            role='status'
                            className='mr-1 text-xs text-zinc-400 tabular-nums'
                        >
                            <Trans>Typing {typing}</Trans>
                        </span>
                    )}
                    {!isTouch && (
                        <ToolButton
                            label={t`Paste text`}
                            disabled={!isConnected || typing !== null}
                            onClick={paste}
                        >
                            <IconClipboardText />
                        </ToolButton>
                    )}
                    {guestClipboard !== '' && (
                        <ToolButton
                            label={t`Copy what the server copied`}
                            onClick={() => copy(guestClipboard)}
                        >
                            <IconCopy />
                        </ToolButton>
                    )}
                    {isDisplay ? (
                        <>
                            {!isTouch && (
                                <ToolButton
                                    label={t`Special keys`}
                                    isPressed={keysOpen}
                                    onClick={() => setKeysOpen(open => !open)}
                                >
                                    <IconKeyboard />
                                </ToolButton>
                            )}
                            <ToolButton
                                label={
                                    fitDisplay
                                        ? t`Show at actual size`
                                        : t`Fit to the window`
                                }
                                onClick={() => setFitDisplay(fits => !fits)}
                            >
                                {fitDisplay ? (
                                    <IconZoomIn />
                                ) : (
                                    <IconAspectRatio />
                                )}
                            </ToolButton>
                        </>
                    ) : (
                        <ToolButton
                            label={
                                isFilled
                                    ? t`Back to 80 columns. Types stty, so use it at a command prompt.`
                                    : t`Fill the window. Types stty, so use it at a command prompt.`
                            }
                            disabled={!isConnected}
                            onClick={fillWindow}
                        >
                            <IconAspectRatio />
                        </ToolButton>
                    )}
                    <ToolButton
                        label={t`Reconnect`}
                        className='max-sm:hidden'
                        onClick={reconnect}
                    >
                        <IconRefresh />
                    </ToolButton>
                    {toggleFullscreen && (
                        <ToolButton
                            label={
                                isFullscreen
                                    ? t`Leave full screen`
                                    : t`Full screen`
                            }
                            onClick={toggleFullscreen}
                        >
                            {isFullscreen ? <IconMinimize /> : <IconMaximize />}
                        </ToolButton>
                    )}
                </div>
            </header>
            {isDisplay && keysOpen && (
                <div
                    className='flex shrink-0 flex-wrap items-center gap-1 border-b border-white/10 bg-zinc-900/60 px-3 py-1.5'
                    onMouseDown={event => event.preventDefault()}
                >
                    {modifierKeys.map(key => (
                        <KeyButton
                            key={key.label}
                            isHeld={held.includes(key.label)}
                            disabled={!isConnected}
                            onClick={() => toggleModifier(key)}
                        >
                            {key.label}
                        </KeyButton>
                    ))}
                    <span className='mx-1 h-5 w-px bg-white/10' />
                    {tapKeys.map(key => (
                        <KeyButton
                            key={key.label}
                            disabled={!isConnected}
                            onClick={() => rfb?.sendKey(key.keysym, key.code)}
                        >
                            {key.label}
                        </KeyButton>
                    ))}
                    <KeyButton
                        disabled={!isConnected}
                        onClick={() => rfb?.sendCtrlAltDel()}
                    >
                        Ctrl+Alt+Del
                    </KeyButton>
                </div>
            )}
            {hasShown && notice}
            <main
                className={cn(
                    'relative min-h-0 flex-1',
                    isTouch && 'px-1 pt-1'
                )}
            >
                {!hasShown && notice}
                {isTouch && (
                    <SoftKeyboard
                        field={field}
                        keys={touchKeys}
                        onPaste={pasteText}
                    />
                )}
                <div
                    ref={target}
                    data-away={isAway || undefined}
                    className={cn(
                        'relative h-full w-full overflow-hidden transition-opacity data-away:opacity-50 [&_.xterm]:flex [&_.xterm]:h-full [&_.xterm]:justify-center [&_.xterm-viewport]:!bg-transparent [&_[data-picture]]:absolute [&_[data-picture]]:inset-0 [&_[data-picture]]:grid [&_[data-picture]]:place-items-center [&_[data-picture]_canvas]:max-h-full [&_[data-picture]_canvas]:max-w-full data-[sharp=true]:[&_canvas]:[image-rendering:pixelated]',
                        // Two fingers still zoom the page.
                        isTouch && 'touch-pinch-zoom [&_.xterm]:items-start'
                    )}
                />
            </main>
            {isTouch && (
                <KeyBar
                    keys={touchKeys}
                    isDisplay={isDisplay}
                    disabled={!isConnected || typing !== null}
                    onPaste={paste}
                    onCtrlAltDel={() => rfb?.sendCtrlAltDel()}
                />
            )}
        </div>
    )
}

/** The other console of the same server, one press away. */
const TypeSwitch = ({
    serverUuid,
    type,
}: {
    serverUuid: string
    type: ConsoleType
}) => {
    const [, remember] = useConsoleType()
    const types = [
        { type: 'novnc', label: t`Display`, icon: IconDeviceDesktop },
        { type: 'xtermjs', label: t`Serial terminal`, icon: IconTerminal2 },
    ] as const

    return (
        <nav
            aria-label={t`Console type`}
            className='flex shrink-0 rounded-md border border-white/15 p-0.5'
        >
            {types.map(({ type: value, label, icon: Icon }) => (
                <Link
                    key={value}
                    to='/servers/$serverUuid/console'
                    params={{ serverUuid }}
                    search={{ type: value }}
                    replace
                    aria-label={label}
                    aria-current={value === type ? 'page' : undefined}
                    onClick={() => remember(value)}
                    className='focus-visible:shadow-focus flex h-7 items-center gap-1.5 rounded px-2 text-xs font-medium text-zinc-400 outline-none hover:text-white aria-[current=page]:bg-zinc-800 aria-[current=page]:text-white max-sm:h-9 max-sm:px-2.5'
                >
                    <Icon className='size-4' />
                    <span className='max-sm:hidden'>{label}</span>
                </Link>
            ))}
        </nav>
    )
}

/** Why there is no live console, and what to do about it. */
const Notice = ({
    serverUuid,
    type,
    readiness,
    refusal,
    failure,
    isBesideOutput,
    onRetry,
}: {
    serverUuid: string
    type: ConsoleType
    readiness: Readiness
    /** What the panel says while `readiness` is `refused`. */
    refusal: Error | null
    failure: Failure | null
    isBesideOutput: boolean
    onRetry: () => void
}) => {
    const { data: server } = useServer(serverUuid, {
        // Nothing else on this page says when it can be started again.
        refetchInterval: ({ state }) =>
            state.data && mustStayOff(state.data) ? 10_000 : false,
    })
    const isKeptOff = !!server && mustStayOff(server)
    const name = server ? isolate(server.name) : t`The server`
    // Said until the console is there, a moment after the server runs.
    const [hasWaited, setHasWaited] = useState(false)
    if (readiness === 'starting' && !hasWaited) setHasWaited(true)
    // Reaches the node, so it is only asked once the display console has
    // failed: a working one has already proven the answer.
    const { data: display } = useDisplayConsole(
        serverUuid,
        type === 'novnc' && failure !== null && readiness === 'running'
    )
    const refreshDisplay = useQueryMutator<DisplayConsole>([
        'servers',
        serverUuid,
        'display-console',
    ])
    const { mutate: enableDisplay, isPending: isEnabling } = useMutation({
        mutationFn: () => enableDisplayConsole(serverUuid),
        onSuccess: status => refreshDisplay(() => status),
        onError: e =>
            toast.add({
                title: t`Couldn't change the display`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })
    const { mutate: send, isPending: isSending } = useMutation({
        mutationFn: (action: PowerAction) =>
            sendPowerCommand(serverUuid, action),
        onError: e =>
            toast.add({
                title: t`Couldn't start the server`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const closedTitle = isBesideOutput
        ? t`The console disconnected`
        : t`Couldn't open the console`

    const body = () => {
        if (readiness === 'node-unreachable') {
            return {
                title: t`This server's node can't be reached`,
                text: t`The console opens again when the node is back.`,
            }
        }
        if (readiness === 'starting') {
            return {
                title: t`Waiting for the server to start`,
                isBusy: true,
            }
        }
        if (readiness === 'off') {
            return {
                title: t`${name} is off`,
                text:
                    isKeptOff &&
                    t`This server can't be started right now. Contact your provider.`,
                action: !isKeptOff &&
                    server?.permissions.includes('power.start') && (
                        <Button
                            variant='outline'
                            className={stageButton}
                            loading={isSending}
                            icon={<IconPlayerPlay />}
                            onClick={() => send('start')}
                        >
                            <Trans>Start</Trans>
                        </Button>
                    ),
            }
        }
        const refused =
            readiness === 'refused' ? refusedByPanel(refusal) : failure
        // These two end by themselves, and the console opens again then.
        if (refused?.code === 'server_suspended') {
            return {
                title: t`This server is suspended`,
                text: (
                    <>
                        {server?.suspensionReason && (
                            <bdi className='block text-zinc-300'>
                                {server.suspensionReason}
                            </bdi>
                        )}
                        {t`Contact your provider to get access back.`}
                    </>
                ),
            }
        }
        if (refused?.code === 'server_busy') {
            return {
                title: t`This server is busy`,
                text: t`The console opens again when that has finished.`,
            }
        }
        if (readiness === 'refused') {
            return { title: closedTitle, text: refused?.message }
        }
        if (!failure || readiness === 'checking') {
            const busyTitle = isBesideOutput ? t`Reconnecting…` : ''

            return {
                title: hasWaited
                    ? t`Waiting for the server to start`
                    : busyTitle,
                isBusy: true,
            }
        }

        // Proxmox refuses a display console on a VM whose display is a serial
        // terminal, and retrying will never help.
        if (display && !display.enabled) {
            const current = display.display ?? 'none'

            return {
                title: t`This server has no display`,
                text: display.restartRequired
                    ? t`It gets one at its next restart.`
                    : t`Its display is set to ${current}. A real one shows up after a restart. The serial terminal keeps working.`,
                action: !display.restartRequired && (
                    <Button
                        variant='outline'
                        className={stageButton}
                        loading={isEnabling}
                        icon={<IconDeviceDesktop />}
                        onClick={() => enableDisplay()}
                    >
                        <Trans>Enable display output</Trans>
                    </Button>
                ),
            }
        }

        return {
            title: closedTitle,
            text: failure.message,
            details: failure.details,
            action: (
                <Button
                    variant='outline'
                    className={stageButton}
                    onClick={onRetry}
                >
                    <IconRefresh />
                    <Trans>Try again</Trans>
                </Button>
            ),
        }
    }

    const { title, text, details, action, isBusy } = body() as {
        title: string
        text?: ReactNode
        details?: string[]
        action?: ReactNode
        isBusy?: boolean
    }

    const content = (
        <>
            {isBusy && <Spinner className='size-5 shrink-0 text-zinc-300' />}
            {(title || text) && (
                <div
                    className={cn(
                        'min-w-0',
                        isBesideOutput ? 'flex-1' : 'space-y-1.5'
                    )}
                >
                    <p className='text-sm font-medium text-zinc-100'>{title}</p>
                    {text && <p className='text-sm text-zinc-400'>{text}</p>}
                    {details && details.length > 0 && (
                        <details className='text-xs text-zinc-500'>
                            <summary className='cursor-pointer py-1 hover:text-zinc-300'>
                                <Trans>Details</Trans>
                            </summary>
                            {details.map(line => (
                                <p key={line} className='font-mono break-words'>
                                    {line}
                                </p>
                            ))}
                        </details>
                    )}
                </div>
            )}
            {action}
        </>
    )

    return isBesideOutput ? (
        <div
            role='status'
            className='flex shrink-0 flex-wrap items-center gap-x-4 gap-y-2 border-b border-white/10 bg-zinc-900/95 px-3 py-2'
        >
            {content}
        </div>
    ) : (
        <div
            role='status'
            className='absolute inset-0 z-10 grid place-items-center bg-zinc-950 p-6'
        >
            <div className='flex max-w-md flex-col items-center gap-4 text-center'>
                {content}
            </div>
        </div>
    )
}

const ToolButton = ({
    label,
    onClick,
    isPressed,
    disabled,
    className,
    children,
}: {
    label: string
    onClick: () => void
    /** For a tool that stays on. */
    isPressed?: boolean
    disabled?: boolean
    className?: string
    children: ReactNode
}) => (
    <Tooltip>
        <TooltipTrigger asChild>
            <Button
                size='icon'
                variant='ghost'
                aria-label={label}
                aria-pressed={isPressed}
                disabled={disabled}
                className={cn(
                    'text-zinc-200 hover:bg-zinc-800 hover:text-white',
                    isPressed && 'bg-zinc-800 text-white',
                    className
                )}
                onClick={onClick}
            >
                {children}
            </Button>
        </TooltipTrigger>
        <TooltipContent className='max-w-64'>{label}</TooltipContent>
    </Tooltip>
)

/**
 * A held modifier is styled as pressed, because there is nothing else on screen
 * to say the guest thinks that key is down.
 */
const KeyButton = ({
    isHeld,
    onClick,
    disabled,
    children,
}: {
    isHeld?: boolean
    onClick: () => void
    disabled?: boolean
    children: ReactNode
}) => (
    <Button
        size='sm'
        variant='ghost'
        aria-pressed={isHeld}
        disabled={disabled}
        className={cn(
            'h-7 min-w-9 px-2 font-mono text-xs text-zinc-200 hover:bg-zinc-800 hover:text-white',
            isHeld &&
                'bg-zinc-100 text-zinc-900 hover:bg-white hover:text-zinc-900'
        )}
        onClick={onClick}
    >
        {children}
    </Button>
)

export default ConsoleView
