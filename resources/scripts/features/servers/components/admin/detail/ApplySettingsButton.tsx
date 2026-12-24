import { useApplyRestoredSettings } from '@/features/servers/admin/api.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

/** Finishes a restore that didn't get to the server's own settings. */
const ApplySettingsButton = ({ uuid }: { uuid: string }) => {
    const { t } = useLingui()
    const settings = useApplyRestoredSettings()

    return (
        <Button
            variant={'outline'}
            size={'sm'}
            loading={settings.isPending}
            onClick={() =>
                settings.mutate(uuid, {
                    onError: e =>
                        toast.add({
                            title: t`Couldn't apply the settings`,
                            description: getApiErrorReason(e),
                            type: 'error',
                        }),
                })
            }
        >
            <Trans>Apply settings again</Trans>
        </Button>
    )
}

export default ApplySettingsButton
