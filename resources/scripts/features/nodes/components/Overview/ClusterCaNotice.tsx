import { useApproveClusterCa } from '@/features/nodes/api.ts'
import type { Node } from '@/types/node.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { type ReactNode, useState } from 'react'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { CopyButton } from '@/components/ui/CopyValue.tsx'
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
import { toast } from '@/components/ui/Toast'

const CHECK_COMMAND =
    'openssl x509 -noout -fingerprint -sha256 -in /etc/pve/pve-root-ca.pem'

/** 32 byte pairs as two lines of 16, so two fingerprints line up to compare. */
const FingerprintLines = ({ value }: { value: string | null }) => {
    const pairs = (value ?? '').split(':')

    return (
        <code
            className={
                'rounded-control bg-field-off text-foreground block px-3 py-2 font-mono text-xs leading-5 break-all shadow-[inset_0_0_0_1px_var(--hairline)]'
            }
        >
            <span className={'block'}>{pairs.slice(0, 16).join(':')}</span>
            <span className={'block'}>{pairs.slice(16).join(':')}</span>
        </code>
    )
}

const Row = ({ label, children }: { label: string; children: ReactNode }) => (
    <div className={'space-y-1.5'}>
        <p className={'text-muted-foreground text-sm'}>{label}</p>
        {children}
    </div>
)

/**
 * A cluster CA the node's agent reported that the panel couldn't verify over
 * a connection its saved CA checks. The saved CA stays in use until an admin
 * compares the new fingerprint with the node's and approves it.
 */
const ClusterCaNotice = ({ node }: { node: Node }) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const approve = useApproveClusterCa()

    return (
        <>
            <Alert variant={'warning'}>
                <AlertTitle>
                    <Trans>Cluster CA changed</Trans>
                </AlertTitle>
                <AlertDescription>
                    <Trans>
                        Convoy uses the current CA until you approve the new
                        one.
                    </Trans>
                </AlertDescription>
                <AlertAction>
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        onClick={() => setOpen(true)}
                    >
                        <Trans>Review</Trans>
                    </Button>
                </AlertAction>
            </Alert>

            <ResponsiveDialog open={open} onOpenChange={setOpen}>
                <ResponsiveDialogContent>
                    <ResponsiveDialogHeader>
                        <ResponsiveDialogTitle>
                            <Trans>Approve the new cluster CA?</Trans>
                        </ResponsiveDialogTitle>
                        <ResponsiveDialogDescription>
                            <Trans>
                                Check that the new fingerprint matches the one
                                on the node.
                            </Trans>
                        </ResponsiveDialogDescription>
                    </ResponsiveDialogHeader>
                    <ResponsiveDialogBody className={'space-y-4'}>
                        <Row label={t`Current`}>
                            <FingerprintLines
                                value={node.clusterCaFingerprint}
                            />
                        </Row>
                        <Row label={t`New`}>
                            <FingerprintLines
                                value={node.pendingClusterCaFingerprint}
                            />
                        </Row>
                        <Row label={t`On the node`}>
                            <div
                                className={
                                    'rounded-control bg-field-off flex items-start gap-2 p-1 pl-3 shadow-[inset_0_0_0_1px_var(--hairline)]'
                                }
                            >
                                <code
                                    className={
                                        'text-foreground min-w-0 flex-1 py-1 font-mono text-xs leading-5 break-all'
                                    }
                                >
                                    {CHECK_COMMAND}
                                </code>
                                <CopyButton
                                    value={CHECK_COMMAND}
                                    label={t`command`}
                                />
                            </div>
                        </Row>
                    </ResponsiveDialogBody>
                    <ResponsiveDialogFooter className={'mt-4'}>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <Button
                            loading={approve.isPending}
                            onClick={() =>
                                approve.mutate(node.id, {
                                    onSuccess: () => {
                                        setOpen(false)
                                        toast.add({
                                            title: t`New CA approved`,
                                            type: 'success',
                                        })
                                    },
                                    onError: e =>
                                        toast.add({
                                            title: t`Couldn't approve the new CA`,
                                            description: getApiErrorReason(e),
                                            type: 'error',
                                        }),
                                })
                            }
                        >
                            <Trans>Approve</Trans>
                        </Button>
                    </ResponsiveDialogFooter>
                </ResponsiveDialogContent>
            </ResponsiveDialog>
        </>
    )
}

export default ClusterCaNotice
