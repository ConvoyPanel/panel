import {
    type ConnectionTestForm,
    testConnection,
} from '@/features/nodes/api.ts'
import { connectionErrorCopy } from '@/features/nodes/connection-errors.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { ConnectionResult } from '@/types/node.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconChevronRight, IconPlugConnected } from '@tabler/icons-react'
import { useState } from 'react'
import { useFormContext } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import { CardFooter } from '@/components/ui/Card'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { StatusDot } from '@/components/ui/Status'
import { toast } from '@/components/ui/Toast'

const TestConnectionButton = ({ nodeId }: { nodeId: number }) => {
    const { t } = useLingui()
    const form = useFormContext<ConnectionTestForm>()
    const [result, setResult] = useState<ConnectionResult | null>(null)
    const [open, setOpen] = useState(false)

    const [state, handle] = useAsyncFunction(async () => {
        try {
            setResult(null)
            const result = await testConnection(nodeId, form.getValues())
            setResult(result)
            if (!result.success) {
                setOpen(true)
            } else {
                /* shouldDirty because the settings page gates Save on the form
                   being dirty: without it the test writes the host's real
                   numbers into the fields while Save stays disabled and no
                   Discard appears, so what is on screen can neither be saved
                   nor reverted.

                   Written as strings, the way the settings page loads them:
                   react-hook-form compares values with Object.is, so a number
                   over an equal string would still mark the form dirty. */
                const filled = { shouldDirty: true }
                const { cpu, memory } = result.data!

                form.setValue('socketCount', String(cpu.socketCount), filled)
                form.setValue('coreCount', String(cpu.coreCount), filled)
                form.setValue('cpuCount', String(cpu.cpuCount), filled)
                form.setValue(
                    'memory',
                    String(Math.floor(memory.total / (1024 * 1024))),
                    filled
                )
            }
        } catch (e) {
            toast.add({
                title: t`Couldn’t test the connection.`,
                type: 'error',
            })
            console.error(e)
        }
    })

    const errorCopy = connectionErrorCopy(result?.errorCode ?? null)

    const askChatGPT = () => {
        const url = new URL('https://chat.openai.com/')
        url.searchParams.set('q', result?.errorMessage ?? '')
        window.open(url.toString(), '_blank')
    }

    return (
        <>
            {/* The connection card's footer: the last result on the left, the
                test on the right. */}
            <CardFooter>
                {result &&
                    (result.success ? (
                        <StatusDot tone={'success'}>
                            <Trans>Connected</Trans>
                        </StatusDot>
                    ) : (
                        <StatusDot tone={'danger'} strong>
                            <Trans>Couldn’t connect</Trans>
                        </StatusDot>
                    ))}
                {/* The icon keeps the icon slot occupied so swapping in the
                    spinner doesn't resize the button mid-click. */}
                <Button
                    type={'button'}
                    variant={'outline'}
                    onClick={handle}
                    icon={<IconPlugConnected className={'size-4'} />}
                    loading={state.loading}
                >
                    <Trans>Test connection</Trans>
                </Button>
            </CardFooter>

            <ResponsiveDialog open={open} onOpenChange={setOpen}>
                <ResponsiveDialogContent>
                    <ResponsiveDialogHeader>
                        <ResponsiveDialogTitle>
                            {errorCopy.title}
                        </ResponsiveDialogTitle>
                        <ResponsiveDialogDescription>
                            {errorCopy.description}
                        </ResponsiveDialogDescription>
                    </ResponsiveDialogHeader>
                    <ResponsiveDialogBody>
                        <details className={'group/details'}>
                            <summary
                                className={
                                    'text-muted-foreground hover:text-foreground flex cursor-pointer list-none items-center gap-1 text-sm [&::-webkit-details-marker]:hidden'
                                }
                            >
                                <IconChevronRight
                                    className={
                                        'size-3.5 transition-transform group-open/details:rotate-90'
                                    }
                                />
                                <Trans>Technical details</Trans>
                            </summary>
                            <p
                                className={
                                    'text-muted-foreground mt-2 font-mono text-xs leading-relaxed break-words'
                                }
                            >
                                {result?.errorMessage}
                            </p>
                        </details>
                    </ResponsiveDialogBody>
                    <ResponsiveDialogFooter>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'}>
                                    <Trans>Close</Trans>
                                </Button>
                            }
                        />
                        <Button onClick={askChatGPT}>
                            <Trans>Ask ChatGPT</Trans>
                        </Button>
                    </ResponsiveDialogFooter>
                </ResponsiveDialogContent>
            </ResponsiveDialog>
        </>
    )
}

export default TestConnectionButton
