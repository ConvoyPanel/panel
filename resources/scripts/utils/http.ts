import { t } from '@lingui/core/macro'
import { notFound } from '@tanstack/react-router'
import { AxiosError, isAxiosError } from 'axios'
import type {
    FieldValues,
    Path,
    UseFormReturn,
    UseFormSetError,
} from 'react-hook-form'

export interface FractalResponseData {
    [k: string]: any
}

export interface FractalResponseList {
    data: FractalResponseData[]
}

export interface FractalPaginatedResponse extends FractalResponseList {
    meta: {
        pagination: {
            total: number
            count: number
            /* eslint-disable camelcase */
            per_page: number
            current_page: number
            total_pages: number
            /* eslint-enable camelcase */
        }
    }
}

export interface PaginatedResult<T> {
    items: T[]
    pagination: PaginationDataSet
}

export interface PaginationDataSet {
    total: number
    count: number
    perPage: number
    currentPage: number
    totalPages: number
}

export function getPaginationSet(data: any): PaginationDataSet {
    return {
        total: data.total,
        count: data.count,
        perPage: data.perPage,
        currentPage: data.currentPage,
        totalPages: data.totalPages,
    }
}

type QueryBuilderFilterValue = string | number | boolean | null

export interface QueryBuilderParams<
    FilterKeys extends string = string,
    SortKeys extends string = string,
> {
    page?: number
    perPage?: number
    filters?: {
        [K in FilterKeys]?:
            | QueryBuilderFilterValue
            | Readonly<QueryBuilderFilterValue[]>
    }
    sorts?: {
        [K in SortKeys]?: -1 | 0 | 1 | 'asc' | 'desc' | null
    }
}

/**
 * Helper function that parses a data object provided and builds query parameters
 * for the Laravel Query Builder package automatically. This will apply sorts and
 * filters deterministically based on the provided values.
 */
export const withQueryBuilderParams = (
    data?: QueryBuilderParams
): Record<string, unknown> => {
    if (!data) return {}

    const filters = Object.keys(data.filters || {}).reduce(
        (obj, key) => {
            const value = data.filters?.[key]

            return !value || value === ''
                ? obj
                : { ...obj, [`filter[${key}]`]: value }
        },
        {} as NonNullable<QueryBuilderParams['filters']>
    )

    const sorts = Object.keys(data.sorts || {}).reduce((arr, key) => {
        const value = data.sorts?.[key]
        if (!value || !['asc', 'desc', 1, -1].includes(value)) {
            return arr
        }

        return [...arr, (value === -1 || value === 'desc' ? '-' : '') + key]
    }, [] as string[])

    return {
        ...filters,
        sort: !sorts.length ? undefined : sorts.join(','),
        page: data.page,
        /* eslint-disable-next-line camelcase */
        per_page: data.perPage,
    }
}

/** Whether a request failed because what it asked for doesn't exist. */
export const isNotFoundError = (error: unknown): boolean =>
    (error as AxiosError | null)?.response?.status === 404

/** Whether the server refused a request because of the state something is in. */
export const isConflictError = (error: unknown): boolean =>
    (error as AxiosError | null)?.response?.status === 409

/** Whether the account may not do or see what the request asked for. */
export const isForbiddenError = (error: unknown): boolean =>
    (error as AxiosError | null)?.response?.status === 403

/** Whether a request failed because nobody is signed in. */
export const isUnauthenticatedError = (error: unknown): boolean =>
    (error as AxiosError | null)?.response?.status === 401

/**
 * Whether a request never reached the panel: no connection, or a proxy in
 * front of a panel that is down or restarting.
 */
export const isUnreachableError = (error: unknown): boolean =>
    isAxiosError(error) &&
    (!error.response || [502, 503, 504].includes(error.response.status))

/** The error code of a request about a server whose node didn't answer. */
export const NODE_UNREACHABLE = 'node_unreachable'

/**
 * Turns a 404 from a route loader into the router's not-found page. Any other
 * failure is swallowed, and the page shows its own error state.
 */
export const processAxiosError = (error: AxiosError) => {
    if (isNotFoundError(error)) {
        throw notFound()
    }
}

/**
 * Throws the router's not-found unless every value is a whole number above
 * zero. Routes keyed by a numeric id call it from `beforeLoad`, which runs
 * before any loader or page sends a request.
 *
 * Without it, `Number('abc')` is NaN. The record is requested at `/NaN`, and
 * `withQueryBuilderParams` drops a NaN filter, so a list meant for one user
 * comes back with everyone's rows.
 */
export const requireNumericIds = (...values: string[]) => {
    if (!values.every(value => /^[1-9]\d*$/.test(value))) {
        throw notFound()
    }
}

interface ValidationErrorResponse {
    message: string
    errors: Record<string, string[]>
}

interface ErrorWithResponse {
    response: {
        status: number
        data: ValidationErrorResponse
    }
}

/** Statuses whose message always says what was refused. */
const REFUSALS = [409, 422]

/**
 * What the panel answers with for an error that has no code of its own: the
 * codes of `App\Support\Api\ErrorCode`. They say no more than the status, and
 * their message isn't written for the person using the page.
 */
const GENERIC_CODES = new Set([
    'bad_request',
    'unauthenticated',
    'forbidden',
    'not_found',
    'method_not_allowed',
    'conflict',
    'body_too_large',
    'csrf_token_mismatch',
    'validation_failed',
    'too_many_requests',
    'server_error',
    'unavailable',
])

/** Why a request got no answer at all, or `null` when it did get one. */
const connectionProblem = (error: unknown): string | null => {
    const { code, response } = (error ?? {}) as Partial<AxiosError>

    if (response || code !== AxiosError.ERR_NETWORK) return null

    return navigator.onLine
        ? t`Couldn't reach the panel. Check your connection and try again.`
        : t`You're offline. Check your connection and try again.`
}

/**
 * The server's own message for a failed request, or `fallback`. A request that
 * never reached the server says so instead.
 *
 * Only messages written for a person are used: the ones with a `code` of their
 * own, from exceptions that implement `HasErrorCode` (see bootstrap/app.php),
 * and those of a 409 or 422, which the panel only sends with a reason.
 * That leaves out a debug-mode stack message, a bare "Server Error" and a 404's
 * "No query results for model".
 *
 * Reach for this instead of hardcoding a string in a catch block: the API
 * already says why a passkey was rejected, and a blanket "Registration failed"
 * throws that away and leaves the user with nothing to act on.
 */
export const getApiErrorMessage = (
    error: unknown,
    fallback: string
): string => {
    const unanswered = connectionProblem(error)

    if (unanswered) return unanswered

    const response = (
        error as {
            response?: {
                status?: number
                data?: { message?: unknown; code?: unknown }
            }
        }
    )?.response
    const data = response?.data
    const isRefusal =
        getApiErrorCode(error) !== null ||
        REFUSALS.includes(response?.status ?? 0)

    if (!isRefusal || typeof data?.message !== 'string') return fallback

    return data.message.trim() === '' ? fallback : data.message
}

/**
 * Why the server refused, for a toast whose title says what failed, or
 * `undefined` when it gave no reason to show. Same contract as
 * `getApiErrorMessage`.
 */
export const getApiErrorReason = (error: unknown): string | undefined =>
    getApiErrorMessage(error, '') || undefined

/**
 * The server's machine-readable error code, or `null` when it only repeats the
 * status.
 *
 * For callers that branch on what went wrong rather than print the sentence.
 * Use it when the UI has better copy for a known failure than the API's own
 * message, as the node overview does for a connection failure.
 */
export const getApiErrorCode = (error: unknown): string | null => {
    const data = (error as { response?: { data?: { code?: unknown } } })
        ?.response?.data

    return typeof data?.code === 'string' && !GENERIC_CODES.has(data.code)
        ? data.code
        : null
}

/**
 * What the refusal is about, or `undefined`: the `details` of a
 * `HasErrorDetails` exception. Which ones, `getApiErrorCode` tells.
 */
export const getApiErrorDetails = <T>(error: unknown): T | undefined =>
    (error as { response?: { data?: { details?: T } } })?.response?.data
        ?.details

/**
 * Converts snake_case string to camelCase.
 */
const toCamelCase = (str: string): string =>
    str.replace(/_([a-z])/g, (_, letter) => letter.toUpperCase())

/**
 * Handles form validation errors by mapping snake_case fields to camelCase and setting errors.
 *
 * @param error - The error object to handle.
 * @param setError - The `setError` function from `react-hook-form`.
 * @param customMapping - An optional object to provide custom field name mappings.
 * @returns A boolean indicating if the error was handled.
 */
export const handleFormErrors = <T extends FieldValues>(
    error: unknown,
    setError: UseFormSetError<T>,
    customMapping: Record<string, string> = {}
): boolean => {
    if (
        error &&
        typeof error === 'object' &&
        'response' in error &&
        (error as ErrorWithResponse).response?.status === 422
    ) {
        const responseData = (error as ErrorWithResponse).response.data

        if (responseData && responseData.errors) {
            const fields = Object.entries(responseData.errors)

            for (const [index, [field, messages]] of fields.entries()) {
                if (messages.length > 0) {
                    // Use custom mapping if available, otherwise convert to camelCase
                    const mappedField =
                        customMapping[field] || toCamelCase(field)

                    setError(
                        mappedField as Path<T>,
                        { type: 'manual', message: messages[0] },
                        { shouldFocus: index === 0 }
                    )
                }
            }
            return true // Indicate that the error was handled
        }
    }

    return false // Indicate that the error was not handled
}

/**
 * Shows why a form wasn't saved: under the fields the server refused, and above
 * the buttons for anything no field shows (`FormErrors`, which every
 * `ResponsiveDialogFooter` includes). `fallback` is for a failure the server
 * gave no reason for.
 *
 * A form outside a dialog has to place a `FormErrors` for this to be seen.
 */
export const setFormError = <T extends FieldValues>(
    form: Pick<UseFormReturn<T>, 'setError'>,
    error: unknown,
    fallback: string,
    customMapping?: Record<string, string>
) => {
    if (handleFormErrors(error, form.setError, customMapping)) return

    form.setError('root.server' as Path<T>, {
        type: 'server',
        message: getApiErrorMessage(error, fallback),
    })
}

/**
 * Whether a 422 refused a field outside `fields`, the server's names for the
 * fields a form shows.
 *
 * `handleFormErrors` sets every error the server sends, but an error only
 * appears under a field the form renders. A form the server can refuse on a
 * field it doesn't show keeps its toast for that case:
 *
 *     if (!handleFormErrors(e, form.setError) || hasFieldErrorsOutside(e, ['name'])) {
 *         toast.add(...)
 *     }
 */
export const hasFieldErrorsOutside = (
    error: unknown,
    fields: readonly string[]
): boolean => {
    const response = (error as Partial<ErrorWithResponse> | null)?.response
    if (response?.status !== 422 || !response.data?.errors) return false

    return Object.keys(response.data.errors).some(
        field => !fields.includes(field)
    )
}
