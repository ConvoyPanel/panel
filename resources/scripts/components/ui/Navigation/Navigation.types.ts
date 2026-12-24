import type { I18n, MessageDescriptor } from '@lingui/core'
import { LinkOptions } from '@tanstack/react-router'
import { ReactNode } from 'react'

import { TablerIcon } from '@/lib/tabler.ts'

/** A message to translate, or a name to show as it was typed. */
export type NavText = MessageDescriptor | string

export const navText = (i18n: I18n, text: NavText): string =>
    typeof text === 'string' ? text : i18n._(text)

export interface Route {
    icon: TablerIcon
    label: MessageDescriptor
    path: string
    activeOptions?: LinkOptions['activeOptions']
    /** Small pill next to the label, e.g. "Beta" / "New". */
    badge?: MessageDescriptor
    /** Render a trailing chevron to signal this item drills into a deeper nav. */
    drilldown?: boolean
}

/** A titled (or untitled) block of nav links. */
export interface NavGroup {
    /** Sentence-case group label. Omit it and the group takes no height for one. */
    label?: MessageDescriptor
    items: Route[]
}

/** A "back" affordance rendered at the top of a drilled-in nav (Vercel style). */
export interface SidebarBack {
    /** e.g. "Servers" → renders "‹ Servers". */
    label: MessageDescriptor
    to: string
}

/**
 * The resource a drilled-in nav belongs to (a server, a node, a user): its mark
 * on a neutral tile, its name, and one identifying line under it (an IP, an
 * FQDN, an email).
 */
export interface SidebarContext {
    /** The resource's name, or a message for a section that has no name. */
    title: NavText
    subtitle?: string
    /** Drawn at 21px on a 32px neutral tile. */
    icon?: TablerIcon
    /**
     * A 32px mark that replaces the tile, for a resource with a picture of its
     * own: a user's avatar.
     */
    mark?: ReactNode
    /**
     * The resource's own page. The breadcrumb links its name here, and pages
     * below it add their own title after it.
     */
    to?: string
    /** Its live state as a `StatusDot`, beside its name in a phone's top bar. */
    status?: ReactNode
}

/**
 * The full sidebar navigation model. Each distinct nav (client root, a specific
 * server, admin, …) carries a stable `key` so the sidebar can animate the swap
 * when you drill between depths.
 */
export interface SidebarNav {
    key: string
    back?: SidebarBack
    context?: SidebarContext
    groups: NavGroup[]
}

/** Callers may still pass a flat list; it becomes a single header-less group. */
export type SidebarNavInput = SidebarNav | Route[]

export const normalizeNav = (input: SidebarNavInput): SidebarNav => {
    if (Array.isArray(input)) {
        return { key: 'default', groups: [{ items: input }] }
    }

    return input
}

/** Flatten every link across groups (mobile sheet, breadcrumb lookups, …). */
export const flattenNav = (nav: SidebarNav): Route[] =>
    nav.groups.flatMap(group => group.items)
