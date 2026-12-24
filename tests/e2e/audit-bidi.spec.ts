import { Locator, Page, expect, test } from '@playwright/test'

import { api, readJson } from './support/api'
import { BIDI_RENAMES, storageState } from './support/users'

test.use({ storageState: storageState('superadmin') })

/**
 * Where each character of `text` sits on screen inside `element`: the
 * horizontal center of its box, in the order the characters are stored.
 */
const characterPositions = (element: Locator, text: string) =>
    element.evaluate((root, needle) => {
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)

        while (walker.nextNode()) {
            const node = walker.currentNode as Text
            const start = node.data.indexOf(needle)
            if (start === -1) continue

            return Array.from(needle, (_, index) => {
                const range = document.createRange()
                range.setStart(node, start + index)
                range.setEnd(node, start + index + 1)
                const box = range.getBoundingClientRect()

                return box.left + box.width / 2
            })
        }

        throw new Error(`"${needle}" isn't in the element`)
    }, text)

const leftToRight = (xs: number[]) =>
    xs.every((x, i) => i === 0 || x > xs[i - 1]!)

const rightToLeft = (xs: number[]) =>
    xs.every((x, i) => i === 0 || x < xs[i - 1]!)

/** The seeded passkey rename that ended at `to`. */
const renameRow = (page: Page, to: string) =>
    page.getByRole('listitem').filter({ hasText: to })

/** Its detail, `from → to`. */
const renameDetail = async (page: Page, to: string) => {
    const row = renameRow(page, to)
    await expect(row).toHaveCount(1)

    return row.getByTitle(new RegExp(to))
}

test.beforeEach(async ({ page }) => {
    await page.goto('/admin/audit-log?area=account')
})

test('keeps an Arabic name in its own order', async ({ page }) => {
    const [from, to] = BIDI_RENAMES.arabic
    const detail = await renameDetail(page, to)

    const name = await characterPositions(detail, from)
    const [arrow] = await characterPositions(detail, '→')
    const after = await characterPositions(detail, to)

    // The Arabic reads right to left, and the arrow and the new name still
    // follow it, left to right.
    expect(rightToLeft(name)).toBe(true)
    expect(Math.max(...name)).toBeLessThan(arrow!)
    expect(arrow!).toBeLessThan(after[0]!)
    expect(leftToRight(after)).toBe(true)

    await expect(
        renameRow(page, to).locator('bdi', { hasText: 'E2E Superadmin' })
    ).toBeVisible()
})

test('ends an override in an old name with the name', async ({ page }) => {
    const [, to] = BIDI_RENAMES.override
    const detail = await renameDetail(page, to)

    const [arrow] = await characterPositions(detail, '→')
    const after = await characterPositions(detail, to)

    // Without isolation the override would run on and reverse "→ E2E key 2",
    // putting the new name to the left of the arrow.
    expect(arrow!).toBeLessThan(after[0]!)
    expect(leftToRight(after)).toBe(true)
})

test('refuses an override in a new name', async ({ page }) => {
    const response = await api(page).post('/api/admin/image-groups', {
        name: 'E2E \u202Egroup',
        is_admin_only: false,
    })

    expect(response.status()).toBe(422)
    expect((await readJson(response)).errors.name[0]).toContain(
        'change text direction'
    )
})
