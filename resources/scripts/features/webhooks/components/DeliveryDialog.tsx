import DeliveryStatusBadge from '@/features/webhooks/components/DeliveryStatusBadge.tsx'
import { type WebhookDelivery, isRetrying } from '@/features/webhooks/types.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { format } from 'date-fns'
import { ReactNode, useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'

interface Props {
    /** The delivery to show, or null when the dialog is closed. */
    delivery: WebhookDelivery | null
    onClose: () => void
    onRedeliver: (delivery: WebhookDelivery) => void
}

/** A fact about the delivery: the key muted, the value in ink (CardDetail's shape). */
const Row = ({ label, children }: { label: string; children: ReactNode }) => (
    <div className={'flex min-h-9 items-center justify-between gap-4'}>
        <dt className={'text-muted-foreground'}>{label}</dt>
        <dd className={'min-w-0 truncate text-right tabular-nums'}>
            {children}
        </dd>
    </div>
)

const Block = ({ label, children }: { label: string; children: ReactNode }) => (
    <div className={'flex flex-col gap-1.5'}>
        <span className={'text-hint text-muted-foreground font-medium'}>
            {label}
        </span>
        {children}
    </div>
)

const Code = ({ children }: { children: string }) => (
    <pre
        className={
            'bg-tray rounded-card shadow-tray max-h-72 overflow-auto p-3 font-mono text-xs break-all whitespace-pre-wrap'
        }
    >
        {children}
    </pre>
)

const none = (
    <span className={'text-faint'}>
        <Trans>None</Trans>
    </span>
)

const DeliveryDialog = ({ delivery, onClose, onRedeliver }: Props) => {
    const { t } = useLingui()
    // Held past close so the contents stay put through the exit animation.
    const [shown, setShown] = useState(delivery)
    if (delivery !== null && delivery !== shown) setShown(delivery)

    return (
        <ResponsiveDialog
            open={delivery !== null}
            onOpenChange={open => !open && onClose()}
        >
            <ResponsiveDialogContent className={'sm:max-w-2xl'}>
                {shown && (
                    <>
                        <ResponsiveDialogHeader>
                            <ResponsiveDialogTitle>
                                {shown.event}
                            </ResponsiveDialogTitle>
                        </ResponsiveDialogHeader>
                        <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                            <dl
                                className={
                                    'flex flex-col [&>*+*]:shadow-[inset_0_1px_0_var(--hairline)]'
                                }
                            >
                                <Row label={t`Status`}>
                                    <DeliveryStatusBadge delivery={shown} />
                                </Row>
                                <Row label={t`Response`}>
                                    {shown.responseStatus ?? none}
                                </Row>
                                <Row label={t`Attempts`}>{shown.attempts}</Row>
                                {shown.nextAttemptAt && (
                                    <Row label={t`Next try`}>
                                        {format(
                                            new Date(shown.nextAttemptAt),
                                            'PPpp'
                                        )}
                                    </Row>
                                )}
                                <Row label={t`Created`}>
                                    {format(new Date(shown.createdAt), 'PPpp')}
                                </Row>
                                <Row label={t`Delivered`}>
                                    {shown.deliveredAt
                                        ? format(
                                              new Date(shown.deliveredAt),
                                              'PPpp'
                                          )
                                        : none}
                                </Row>
                            </dl>
                            {shown.error && (
                                <Block label={t`Error`}>
                                    <p className={'text-danger-text'}>
                                        {shown.error}
                                    </p>
                                </Block>
                            )}
                            <Block label={t`Payload`}>
                                <Code>
                                    {JSON.stringify(shown.payload, null, 2)}
                                </Code>
                            </Block>
                            <Block label={t`Response body`}>
                                {shown.responseBody ? (
                                    <Code>{shown.responseBody}</Code>
                                ) : (
                                    none
                                )}
                            </Block>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'}>
                                        <Trans>Close</Trans>
                                    </Button>
                                }
                            />
                            <Button
                                disabled={
                                    shown.status === 'pending' &&
                                    !isRetrying(shown)
                                }
                                onClick={() => onRedeliver(shown)}
                            >
                                <Trans>Redeliver</Trans>
                            </Button>
                        </ResponsiveDialogFooter>
                    </>
                )}
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeliveryDialog
