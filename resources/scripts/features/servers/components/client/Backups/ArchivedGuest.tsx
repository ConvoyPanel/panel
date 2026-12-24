import { Trans, useLingui } from '@lingui/react/macro'
import type { ReactNode } from 'react'

const Row = ({ label, children }: { label: string; children: ReactNode }) => (
    <div className={'flex flex-col gap-0.5 py-2'}>
        <dt>{label}</dt>
        <dd className={'text-foreground wrap-anywhere tabular-nums'}>
            {children}
        </dd>
    </div>
)

interface Props {
    guest: App.Data.Server.Backup.ArchivedGuestData
}

/**
 * The VM in a backup that Convoy doesn't know as the server's, for the
 * administrator who can tell whether it was.
 */
const ArchivedGuest = ({ guest }: Props) => {
    const { t } = useLingui()
    const { name, addresses, uuid, serverUuid } = guest

    return (
        <>
            <p>
                <Trans>
                    If it's another VM, this server's owner gets the data on its
                    disks.
                </Trans>
            </p>
            <dl
                className={
                    'mt-2 [&>*+*]:shadow-[inset_0_1px_0_var(--hairline)]'
                }
            >
                {name && (
                    <Row label={t`Name in the backup`}>
                        <bdi>{name}</bdi>
                    </Row>
                )}
                {addresses.length > 0 && (
                    <Row label={t`Address in the backup`}>
                        {addresses.join(', ')}
                    </Row>
                )}
                <Row label={t`UUID in the backup`}>{uuid ?? t`None`}</Row>
                <Row label={t`This server's UUID`}>{serverUuid ?? t`None`}</Row>
            </dl>
        </>
    )
}

export default ArchivedGuest
