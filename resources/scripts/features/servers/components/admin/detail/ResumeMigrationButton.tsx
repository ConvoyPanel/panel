import { useResumeMigration } from '@/features/servers/admin/migration.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

/** Goes on with a migration that failed when the server was on its new node already. */
const ResumeMigrationButton = ({ uuid }: { uuid: string }) => {
    const { t } = useLingui()
    const migration = useResumeMigration()

    return (
        <Button
            variant={'outline'}
            size={'sm'}
            loading={migration.isPending}
            onClick={() =>
                migration.mutate(uuid, {
                    onError: e =>
                        toast.add({
                            title: t`Couldn't try the migration again`,
                            description: getApiErrorReason(e),
                            type: 'error',
                        }),
                })
            }
        >
            <Trans>Try again</Trans>
        </Button>
    )
}

export default ResumeMigrationButton
