/**
 * Where to go once signed in: the page in `?redirect=`, or home. Only a path
 * on this panel, since anyone can put anything in the address.
 */
export const redirectPath = (redirect?: string): string =>
    redirect ? `/${redirect.replace(/^[\s/\\]+/, '')}` : '/'
