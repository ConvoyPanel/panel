import { getApiErrorMessage, isForbiddenError } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { ComponentProps } from 'react'

import { Button } from '@/components/ui/Button'

import SimpleEmptyState from './SimpleEmptyState.tsx'

interface Props extends ComponentProps<'div'> {
    /**
     * What failed. A refusal then says so instead of offering a retry that
     * can't work, and a coded error shows the API's own sentence.
     */
    error?: unknown
    onRetry?: () => void
    title?: string
    description?: string
}

const CollectionErrorState = ({
    error,
    onRetry,
    title,
    description,
    ...props
}: Props) => {
    const { t } = useLingui()

    if (isForbiddenError(error)) {
        return (
            <SimpleEmptyState
                {...props}
                illustration={'shield'}
                title={t`You don't have access to this`}
            />
        )
    }

    return (
        <SimpleEmptyState
            {...props}
            illustration={'alert'}
            title={title ?? t`Couldn’t load this content`}
            description={
                description ??
                getApiErrorMessage(
                    error,
                    t`Try again. If the problem continues, check your connection.`
                )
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
