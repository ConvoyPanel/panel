import { useLingui } from '@lingui/react'
import { IconChevronRight } from '@tabler/icons-react'
import { Link, useRouterState } from '@tanstack/react-router'
import { Fragment } from 'react'

import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/Breadcrumb'
import {
    SidebarNav,
    navText,
} from '@/components/ui/Navigation/Navigation.types.ts'
import { useCrumbTitles } from '@/components/ui/Navigation/use-crumb-title.ts'

interface Props {
    nav: SidebarNav
}

interface Crumb {
    title: string
    path: string
}

const trim = (path: string) =>
    path.length > 1 ? path.replace(/\/+$/, '') : path

/**
 * The trail of route titles, using each matched route's `staticData.title`,
 * or the record's own name where the page supplies one (`useCrumbTitle`).
 *
 * A workspace's layout route carries a title of its own ("Dashboard") so the
 * document title has a section; the trail leaves it off once there is a page
 * below it, so the admin server list reads "Servers", not "Dashboard > Servers".
 *
 * Inside a resource (a nav with a `context`), the trail is the resource's list,
 * then its name, then whatever page below it has a title: "Nodes > pve-ams-02 >
 * Storages". The resource's own overview adds nothing after the name. Each
 * crumb is isolated, since a name is whatever someone typed.
 */
const Breadcrumbs = ({ nav }: Props) => {
    const { i18n } = useLingui()
    const matches = useRouterState({ select: s => s.matches })
    const named = useCrumbTitles(s => s.titles)

    const titled: Crumb[] = []
    for (const match of matches) {
        const title = named[match.id] ?? match.staticData?.title
        if (!title) continue

        const path = trim(match.pathname)
        // An index route repeats its parent's path; keep the first title.
        if (titled.at(-1)?.path === path) continue

        titled.push({ title: navText(i18n, title), path })
    }

    let crumbs: Crumb[]
    const { back, context } = nav

    if (context?.to) {
        const root = trim(context.to)
        crumbs = [
            ...(back ? [{ title: i18n._(back.label), path: back.to }] : []),
            { title: navText(i18n, context.title), path: root },
            ...titled.filter(crumb => crumb.path.startsWith(`${root}/`)),
        ]
    } else {
        crumbs = titled.length > 1 ? titled.slice(1) : titled
    }

    return (
        <Breadcrumb className='hidden min-w-0 md:flex'>
            <BreadcrumbList className='text-muted-foreground min-w-0 flex-nowrap gap-2 sm:gap-2'>
                {crumbs.map((crumb, index) => (
                    <Fragment key={crumb.path}>
                        <BreadcrumbItem className='min-w-0'>
                            {index === crumbs.length - 1 ? (
                                <BreadcrumbPage className='text-foreground truncate font-medium'>
                                    <bdi>{crumb.title}</bdi>
                                </BreadcrumbPage>
                            ) : (
                                <BreadcrumbLink
                                    asChild
                                    className='focus-visible:shadow-focus truncate rounded-sm outline-none'
                                >
                                    <Link to={crumb.path}>
                                        <bdi>{crumb.title}</bdi>
                                    </Link>
                                </BreadcrumbLink>
                            )}
                        </BreadcrumbItem>
                        {index < crumbs.length - 1 ? (
                            <BreadcrumbSeparator className='text-placeholder'>
                                <IconChevronRight
                                    aria-hidden
                                    className='size-3.5'
                                    stroke={2}
                                />
                            </BreadcrumbSeparator>
                        ) : null}
                    </Fragment>
                ))}
            </BreadcrumbList>
        </Breadcrumb>
    )
}

export default Breadcrumbs
