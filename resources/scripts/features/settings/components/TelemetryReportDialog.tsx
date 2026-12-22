import { useTelemetryReport } from '@/features/settings/api.ts'
import { Trans } from '@lingui/react/macro'

import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogContent,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    open: boolean
    onOpenChange: (open: boolean) => void
}

const TelemetryReportDialog = ({ open, onOpenChange }: Props) => {
    const { data: report, isLoading, isError } = useTelemetryReport(open)

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent className={'sm:max-w-2xl'}>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Telemetry report</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody>
                    {isLoading && <Skeleton className={'rounded-card h-96'} />}
                    {isError && (
                        <p className={'text-muted-foreground text-sm'}>
                            <Trans>Couldn't build the report.</Trans>
                        </p>
                    )}
                    {report && (
                        <pre
                            className={
                                'bg-tray rounded-card shadow-tray max-h-[60vh] overflow-auto p-3 font-mono text-xs'
                            }
                        >
                            {JSON.stringify(report, null, 2)}
                        </pre>
                    )}
                </ResponsiveDialogBody>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default TelemetryReportDialog
