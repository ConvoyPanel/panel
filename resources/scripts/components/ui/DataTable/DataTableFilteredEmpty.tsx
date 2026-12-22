import { Trans, useLingui } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'

interface Props {
    onClear: () => void
}

/**
 * Default no-results state for a collection that holds records but has none
 * matching the active search/filters. Distinct from a collection's contextual
 * `emptyState`, which means "nothing has been created yet" and carries the
 * create action instead.
 */
const DataTableFilteredEmpty = ({ onClear }: Props) => {
    const { t } = useLingui()

    return (
        <SimpleEmptyState
            illustration={'search'}
            title={t`No matching results`}
            description={t`Change the search or clear the filters.`}
            action={
                <Button variant={'outline'} onClick={onClear}>
                    <Trans>Clear filters</Trans>
                </Button>
            }
        />
    )
}

export default DataTableFilteredEmpty
