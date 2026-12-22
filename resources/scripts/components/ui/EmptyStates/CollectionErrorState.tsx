import { Trans, useLingui } from '@lingui/react/macro'
import { ComponentProps } from 'react'

import { Button } from '@/components/ui/Button'

import SimpleEmptyState from './SimpleEmptyState.tsx'

interface Props extends ComponentProps<'div'> {
    onRetry?: () => void
    title?: string
    description?: string
}

const CollectionErrorState = ({
    onRetry,
    title,
    description,
    ...props
}: Props) => {
    const { t } = useLingui()

    return (
        <SimpleEmptyState
            {...props}
            illustration={'alert'}
            title={title ?? t`Couldn’t load this content`}
            description={
                description ??
                t`Try again. If the problem continues, check your connection.`
            }
            action={
                onRetry ? (
                    <Button variant={'outline'} onClick={() => onRetry()}>
                        <Trans>Try again</Trans>
                    </Button>
                ) : undefined
            }
        />
    )
}

export default CollectionErrorState
