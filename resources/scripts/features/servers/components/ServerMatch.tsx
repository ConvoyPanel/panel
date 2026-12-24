import { t } from '@lingui/core/macro'

type Match = App.Data.Server.ServerMatchData

export const matchLabel = ({ field, value }: Match) =>
    field === 'vmid' ? t`VMID ${value}` : value

/** What a search found a server by, for a row that doesn't say it already. */
const ServerMatch = ({ match }: { match: Match | null }) =>
    match && (
        <span className='text-hint text-muted-foreground min-w-0 truncate'>
            <bdi>{matchLabel(match)}</bdi>
        </span>
    )

export default ServerMatch
