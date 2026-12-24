import {
    NODE_UNREACHABLE,
    getApiErrorCode,
    isNotFoundError,
} from '@/utils/http.ts'
import { type DefaultError, QueryClient } from '@tanstack/react-query'
import { AxiosError } from 'axios'

/**
 * A 4xx is a verdict, not a blip: the same request repeated gets the same
 * answer, so React Query's default `retry: 3` just delays the truth. It cost
 * real debugging time once — the passkey list fetched behind
 * RequireIdentityConfirmation, 403'd, and then sat pending through three
 * backoffs (1s/2s/4s) while the user confirmed, so whichever retry happened to
 * land afterwards is what painted. A multi-second skeleton with no relation to
 * how long anything took, and an error state if they confirmed too slowly.
 *
 * Gating such a query on `enabled` is still the right fix (see
 * `useIdentityConfirmed`) — this just stops the failure mode being expensive
 * when something slips through.
 *
 * 408 and 429 are the exceptions: those genuinely are "try again", and the
 * default backoff is the right way to.
 *
 * A node that didn't answer is a settled answer too. The panel already waited
 * for it once per request, so three more tries hold a skeleton on screen for
 * the better part of a minute.
 */
const isRetryable = (error: unknown): boolean => {
    if (getApiErrorCode(error) === NODE_UNREACHABLE) return false

    const status = (error as AxiosError)?.response?.status

    if (!status || status < 400 || status >= 500) return true

    return status === 408 || status === 429
}

/**
 * A panel that is restarting, or a lost connection, is often back within
 * seconds. A 500 rarely fixes itself, so one more try is enough before the
 * page says what's wrong.
 */
const maxRetries = (error: unknown): number => {
    const status = (error as AxiosError)?.response?.status

    return status && status >= 500 && ![502, 503, 504].includes(status) ? 1 : 3
}

/**
 * A `refetchInterval` that stops after a 404: the record is gone, and asking
 * again gets the same answer. Use it for any query that polls a single record.
 *
 * The error is typed as `DefaultError` so the query's own error type is still
 * inferred as that, and not as `unknown`.
 */
export const pollUntilNotFound =
    (ms: number) =>
    (query: { state: { error: DefaultError | null } }): number | false =>
        isNotFoundError(query.state.error) ? false : ms

export const queryClient = new QueryClient({
    defaultOptions: {
        queries: {
            staleTime: 30_000,
            refetchOnWindowFocus: false,
            retry: (failureCount, error) =>
                isRetryable(error) && failureCount < maxRetries(error),
        },
    },
})
