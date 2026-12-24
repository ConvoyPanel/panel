import { useUser } from '@/features/auth/api.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import { holdsPermission } from '@/features/users/reach.ts'
import { type AnyRouter, useRouter } from '@tanstack/react-router'

import type { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'

/*
 * An admin page names the permission its data needs once, in its route's
 * `staticData`. The guard on `/admin`, the sidebars, the search and `PageLink`
 * all read it from there, so none of them offers a page that answers with 403.
 */

interface Page {
    staticData?: { permission?: AdminPermission }
}

/** Whether a role opens a page: a route and every route around it. */
export const holdsPages = (held: AdminPermission[], pages: Page[]) =>
    pages.every(
        ({ staticData }) =>
            !staticData?.permission ||
            holdsPermission(held, staticData.permission)
    )

/** The signed-in admin opened a page that their role doesn't include. */
export class PageAccessError extends Error {}

/** Whether the signed-in account can open the page at a path. */
export const usePageAccess = () => {
    const router: AnyRouter = useRouter()
    const { data: user } = useUser()
    const held = user?.adminPermissions ?? []

    return (path: string) =>
        holdsPages(
            held,
            router
                .getMatchedRoutes(path)
                .matchedRoutes.map(({ options }) => options)
        )
}

/** A nav with only the pages that open. */
export const openPages = (
    nav: SidebarNav,
    canOpen: (path: string) => boolean
): SidebarNav => ({
    ...nav,
    groups: nav.groups
        .map(group => ({
            ...group,
            items: group.items.filter(({ path }) => canOpen(path)),
        }))
        .filter(({ items }) => items.length > 0),
})
