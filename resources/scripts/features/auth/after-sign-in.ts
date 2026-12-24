import { landingPath } from '@/features/auth/landing.ts'

/**
 * `path` as options for `navigate` or `redirect`, with its query. The API
 * reference is a page of the server's rather than a route of this app, so it
 * takes a full load.
 */
export const openPath = (path: string) => ({
    href: path,
    reloadDocument: path.startsWith('/api/docs'),
})

/** Where a sign-in goes on to: the page that asked for it, or `landingPath`. */
export const afterSignIn = async (redirect?: string) =>
    openPath(await landingPath(redirect))
