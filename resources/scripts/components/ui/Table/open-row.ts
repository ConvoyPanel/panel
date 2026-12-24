import { MouseEvent } from 'react'

const CONTROL =
    'a, button, input, label, select, textarea, [role=button], [role=checkbox], [role=switch], [data-tooltip]'

/**
 * A tap on a phone row opens what the row's first link does, wherever it lands.
 * The link alone is a few letters wide. Goes on the `role='list'` element.
 */
export const openRow = (event: MouseEvent<HTMLElement>) => {
    const target = event.target as Element
    // Null for a tap in a menu or dialog the row opened: React hands those
    // here too, though they are elsewhere in the page.
    const row = target.closest('[role=listitem]')

    if (!row || event.defaultPrevented || target.closest(CONTROL)) return

    row.querySelector<HTMLAnchorElement>('a[href]')?.click()
}

/** A row that opens something darkens while it is pressed. */
export const pressedRow = [
    '[&>[role=listitem]:has(a[href])]:cursor-pointer',
    '[&>[role=listitem]:has(a[href]):active:not(:has(button:active,[role=checkbox]:active,[role=switch]:active))]:bg-hover',
].join(' ')
