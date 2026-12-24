import {
    type ConsoleType,
    type DisplayConsole,
    type SerialConsole,
    enableDisplayConsole,
    enableSerialConsole,
    useDisplayConsole,
    useSerialConsole,
} from '@/features/servers/console/api'
import useConsoleType from '@/features/servers/console/use-console-type.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import type { Server } from '@/types/server'
import { getApiErrorReason } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconDeviceDesktop, IconTerminal2 } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { Link, useNavigate } from '@tanstack/react-router'
import { useState } from 'react'

import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import {
    Item,
    ItemContent,
    ItemDescription,
    ItemMedia,
    ItemTitle,
} from '@/components/ui/Item'
import { Label } from '@/components/ui/Label'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogContent,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const consoles = [
    {
        type: 'novnc',
        label: msg`Display`,
        icon: IconDeviceDesktop,
        description: msg`Graphical output with mouse and keyboard. Use this for installers and boot screens.`,
    },
    {
        type: 'xtermjs',
        label: msg`Serial terminal`,
        icon: IconTerminal2,
        description: msg`Text only, with copy and paste. Holds up over a slow connection.`,
    },
] satisfies {
    type: ConsoleType
    label: MessageDescriptor
    icon: typeof IconTerminal2
    description: MessageDescriptor
}[]

export const consoleLink = (uuid: string, type: ConsoleType) => ({
    to: '/servers/$serverUuid/console' as const,
    params: { serverUuid: uuid },
    search: { type },
})

/**
 * Opening the console from the overview. `open` goes straight into the type
 * this browser used last; with nothing remembered it opens the picker, which
 * explains the two before committing to one. Every way in records the type on
 * the way through.
 */
export const useConsoleLauncher = (server: Server | undefined) => {
    const [lastUsed, rememberConsoleType] = useConsoleType()
    const [picking, setPicking] = useState(false)
    const navigate = useNavigate()

    const launched = (type: ConsoleType) => () => {
        rememberConsoleType(type)
        setPicking(false)
    }

    const open = () => {
        if (!server) return
        if (!lastUsed) return setPicking(true)

        launched(lastUsed)()
        navigate(consoleLink(server.uuid, lastUsed))
    }

    return { lastUsed, launched, open, picking, setPicking }
}

interface ConsolePickerProps {
    server: Server
    open: boolean
    onOpenChange: (open: boolean) => void
    lastUsed: ConsoleType | null
    launched: (type: ConsoleType) => () => void
}

/** The two consoles side by side, with what each one needs to work. */
export const ConsolePicker = ({
    server,
    open,
    onOpenChange,
    lastUsed,
    launched,
}: ConsolePickerProps) => {
    const { i18n } = useLingui()
    const [newWindow, setNewWindow] = useState(false)

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            {/* Grows out of Open console; from the menu it opens centered. */}
            <ResponsiveDialogContent placement={'trigger'}>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Open console</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody className={'flex flex-col gap-2'}>
                    {consoles.map(
                        ({ type, label, description, icon: Icon }) => (
                            <div key={type} className={'flex flex-col gap-2'}>
                                <Item
                                    asChild
                                    variant={'outline'}
                                    size={'sm'}
                                    // A row here is one of two choices, not an
                                    // entry in a list.
                                    role={undefined}
                                >
                                    <Link
                                        {...consoleLink(server.uuid, type)}
                                        target={
                                            newWindow ? '_blank' : undefined
                                        }
                                        rel={
                                            newWindow
                                                ? 'noopener noreferrer'
                                                : undefined
                                        }
                                        onClick={launched(type)}
                                        className={'hover:border-ring'}
                                    >
                                        <ItemMedia variant={'icon'}>
                                            <Icon />
                                        </ItemMedia>
                                        <ItemContent>
                                            <ItemTitle>
                                                {i18n._(label)}
                                                {lastUsed === type && (
                                                    <Badge variant={'neutral'}>
                                                        <Trans>Last used</Trans>
                                                    </Badge>
                                                )}
                                            </ItemTitle>
                                            <ItemDescription>
                                                {i18n._(description)}
                                            </ItemDescription>
                                        </ItemContent>
                                    </Link>
                                </Item>
                                {type === 'xtermjs' && (
                                    <SerialDeviceNotice
                                        server={server}
                                        open={open}
                                    />
                                )}
                                {type === 'novnc' && (
                                    <DisplayOutputNotice
                                        server={server}
                                        open={open}
                                    />
                                )}
                            </div>
                        )
                    )}
                    <Label className={'text-muted-foreground mt-1 font-normal'}>
                        <Checkbox
                            checked={newWindow}
                            onCheckedChange={checked => setNewWindow(checked)}
                        />
                        <Trans>Open in a new window</Trans>
                    </Label>
                </ResponsiveDialogBody>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

/**
 * The serial console attaches to a serial device on the VM, and a server built
 * before those were provisioned has none — the terminal then closes without
 * ever carrying a frame. Rather than hiding or disabling the option, say what
 * is missing and offer to add it; PVE cannot hot-add the device, so the reward
 * for enabling it is a restart the user chooses to make.
 */
const SerialDeviceNotice = ({
    server,
    open,
}: {
    server: Server
    open: boolean
}) => {
    const { t } = useLingui()
    // Reaches the node, so it is only asked for once the dialog is actually up.
    const { data: serial, isPending } = useSerialConsole(server.uuid, open)
    const refresh = useQueryMutator<SerialConsole>([
        'servers',
        server.uuid,
        'serial-console',
    ])

    const { mutate, isPending: enabling } = useMutation({
        mutationFn: () => enableSerialConsole(server.uuid),
        onSuccess: status => refresh(() => status),
        onError: e =>
            toast.add({
                title: t`Could not add the serial device`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    if (isPending || !serial || serial.enabled) return null

    const { name } = server

    return (
        <div
            className={
                'text-muted-foreground border-border ml-2 flex flex-col gap-2 border-l pl-3 text-xs'
            }
        >
            {serial.restartRequired ? (
                <p>
                    <Trans>
                        The serial device is added but only appears once the
                        server boots. Restart <bdi>{name}</bdi> to finish
                        enabling it.
                    </Trans>
                </p>
            ) : (
                <>
                    <p>
                        <Trans>
                            This server has no serial device, so the terminal
                            will connect to nothing. Adding one takes a restart.
                        </Trans>
                    </p>
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        className={'w-fit'}
                        loading={enabling}
                        onClick={() => mutate()}
                    >
                        <Trans>Add serial device</Trans>
                    </Button>
                </>
            )}
        </div>
    )
}

/**
 * The display console's counterpart to a missing serial device.
 *
 * A VM whose display is a serial terminal — the standard recipe for cloud
 * images — is started with `-nographic`, so QEMU has no VNC server and Proxmox
 * refuses the session with "No VNC display is present". Nothing about that
 * names the setting responsible, so say it here and offer to change it; PVE
 * cannot change a running VM's display, so this too costs a restart.
 */
const DisplayOutputNotice = ({
    server,
    open,
}: {
    server: Server
    open: boolean
}) => {
    const { t } = useLingui()
    const { data: display, isPending } = useDisplayConsole(server.uuid, open)
    const refresh = useQueryMutator<DisplayConsole>([
        'servers',
        server.uuid,
        'display-console',
    ])

    const { mutate, isPending: enabling } = useMutation({
        mutationFn: () => enableDisplayConsole(server.uuid),
        onSuccess: status => refresh(() => status),
        onError: e =>
            toast.add({
                title: t`Could not change the display`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    if (isPending || !display || display.enabled) return null

    const { name } = server
    const displayType = display.display

    return (
        <div
            className={
                'text-muted-foreground border-border ml-2 flex flex-col gap-2 border-l pl-3 text-xs'
            }
        >
            {display.restartRequired ? (
                <p>
                    <Trans>
                        The display is set but only takes effect once the server
                        boots. Restart <bdi>{name}</bdi> to finish enabling it.
                    </Trans>
                </p>
            ) : (
                <>
                    <p>
                        <Trans>
                            This server's display is set to{' '}
                            <code>{displayType}</code>, so it has no screen for
                            the display console to show. Giving it one takes a
                            restart, and does not affect the serial console.
                        </Trans>
                    </p>
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        className={'w-fit'}
                        loading={enabling}
                        onClick={() => mutate()}
                    >
                        <Trans>Enable display output</Trans>
                    </Button>
                </>
            )}
        </div>
    )
}
