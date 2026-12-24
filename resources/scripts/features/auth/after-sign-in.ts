/**
 * Where a sign-in goes on to, as options for `navigate`: the page that asked for
 * it, with its query, or the server list. The API reference is a page of the
 * server's rather than a route of this app, so it takes a full load.
 */
export const afterSignIn = (redirect?: string) => {
    const href = redirect ? `/${redirect.slice(1)}` : '/'

    return { href, reloadDocument: href.startsWith('/api/docs') }
}
