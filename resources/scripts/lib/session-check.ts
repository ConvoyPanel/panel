import { getApiErrorCode } from '@/utils/http.ts'
import type { AxiosError } from 'axios'

/**
 * The link between a refused request and the check for an ended sign-in
 * (features/auth/components/SessionEnded). The request layer only says that
 * something looks like one; whether it is gets asked once, there.
 */
let listener: (() => void) | null = null

/**
 * 401 is an ended session. 419 is one too when the session itself is gone: a
 * new, empty one holds another CSRF token, and that is checked first. A
 * suspended account keeps answering 403.
 */
const mayMeanSignedOut = (error: AxiosError) =>
    error.response?.status === 401 ||
    error.response?.status === 419 ||
    getApiErrorCode(error) === 'account_suspended'

export const checkSessionAfter = (error: AxiosError) => {
    if (mayMeanSignedOut(error)) listener?.()
}

/** Calls `check` for every request that was refused for want of a session. */
export const onSessionDoubt = (check: () => void) => {
    listener = check

    return () => {
        if (listener === check) listener = null
    }
}
