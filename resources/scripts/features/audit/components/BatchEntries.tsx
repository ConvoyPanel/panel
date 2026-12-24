import { type AuditEntry, adminAuditQueries } from '@/features/audit/api.ts'
import AuditFeed from '@/features/audit/components/AuditFeed.tsx'
import { plural } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'

import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogContent,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'

interface Props {
    entry: AuditEntry & { batchSize: number }
}

/** How many servers one line of the log stands for, which opens the list of them. */
const BatchEntries = ({ entry }: Props) => {
    const [open, setOpen] = useState(false)
    const [page, setPage] = useState(1)

    const { data, isLoading, isError, refetch } = useQuery({
        ...adminAuditQueries.list({
            page,
            filters: { batch: entry.batch ?? '' },
        }),
        enabled: open,
    })

    return (
        <>
            <button
                type='button'
                onClick={() => setOpen(true)}
                className='hover:text-foreground shrink-0 underline underline-offset-4'
            >
                {entry.subject?.type === 'server'
                    ? plural(entry.batchSize, {
                          one: '# server',
                          other: '# servers',
                      })
                    : plural(entry.batchSize, {
                          one: '# change',
                          other: '# changes',
                      })}
            </button>
            <ResponsiveDialog open={open} onOpenChange={setOpen}>
                <ResponsiveDialogContent className='sm:max-w-[680px]'>
                    <ResponsiveDialogHeader>
                        <ResponsiveDialogTitle>
                            <Trans>Changes made together</Trans>
                        </ResponsiveDialogTitle>
                    </ResponsiveDialogHeader>
                    <ResponsiveDialogBody>
                        <div className='max-h-[65vh] overflow-y-auto'>
                            <AuditFeed
                                data={data}
                                isLoading={isLoading}
                                isError={isError}
                                onRetry={refetch}
                                page={page}
                                onPageChange={setPage}
                                showSubject
                            />
                        </div>
                    </ResponsiveDialogBody>
                </ResponsiveDialogContent>
            </ResponsiveDialog>
        </>
    )
}

export default BatchEntries
