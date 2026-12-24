/** Longest wait on a page that never goes idle. */
const TIMEOUT_MS = 4000

/**
 * Runs `task` once the browser has nothing better to do, for code that will
 * probably be needed later. Safari has no `requestIdleCallback`.
 */
export const whenIdle = (task: () => void) => {
    if (typeof window.requestIdleCallback === 'function') {
        const id = window.requestIdleCallback(task, { timeout: TIMEOUT_MS })

        return () => window.cancelIdleCallback(id)
    }

    const timer = window.setTimeout(task, TIMEOUT_MS / 2)

    return () => window.clearTimeout(timer)
}
