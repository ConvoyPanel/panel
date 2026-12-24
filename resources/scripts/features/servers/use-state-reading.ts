import {
    GUEST_MISSING,
    GUEST_NOT_RECOGNIZED,
    NODE_UNREACHABLE,
    getApiErrorCode,
    isConflictError,
    isNotFoundError,
} from '@/utils/http.ts'
import type { UseQueryResult } from '@tanstack/react-query'
import { useEffect, useState } from 'react'

/** What makes an earlier reading worthless too. */
const voids: (string | null)[] = [
    NODE_UNREACHABLE,
    GUEST_MISSING,
    GUEST_NOT_RECOGNIZED,
]

export interface StateReading {
    /** Asked, and nobody can say. */
    isUnknown: boolean
    /**
     * The error, when the panel has no state for the server at all: it's
     * suspended, being worked on or gone.
     */
    refusal: Error | null
}

/**
 * What a polled guest state is worth.
 *
 * Consumers must not key an error state off `isError` here. The query polls,
 * and a refetch of a query that has never succeeded puts it back to pending
 * and restarts the retry cycle, so `isError` is only true between one cycle
 * failing and the next beginning. A tile keyed on it flickers skeleton →
 * Unknown → skeleton. When this polled every 50ms the window was too short to
 * paint at all: the four overview tiles sat on their loading skeleton
 * *forever* against an unreachable node, which reads as "still loading" for
 * something that is never going to arrive.
 *
 * So the failure is latched. It clears on the first success, so a node that
 * comes back repaints on its own. A node known to be unreachable is unknown
 * even with an earlier reading, which would otherwise stay on screen as if the
 * server were still in it. The same goes for one whose VM is gone or turned out
 * to be another server's. A node that the server's record says is away isn't
 * waited for either: a request to it can take until its timeout.
 */
const useStateReading = (
    query: UseQueryResult<unknown>,
    isNodeUnreachable: boolean
): StateReading => {
    const { data, error, isError, isSuccess } = query
    const [failure, setFailure] = useState<Error | null>(null)

    useEffect(() => {
        if (isError) setFailure(error)
        if (isSuccess) setFailure(null)
    }, [error, isError, isSuccess])

    return {
        isUnknown:
            (failure !== null && data === undefined) ||
            voids.includes(getApiErrorCode(error)) ||
            (isNodeUnreachable && !isSuccess),
        refusal:
            isNotFoundError(failure) || isConflictError(failure)
                ? failure
                : null,
    }
}

export default useStateReading
