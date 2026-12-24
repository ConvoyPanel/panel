import { Page, expect, test } from '@playwright/test'

import { readJson } from './support/api'
import { LIMITS_SERVER, storageState } from './support/users'

interface Look {
    opacity: number
    /** How far it is from where it rests, in px. */
    top: number
}

type Frame = Record<string, Look | undefined>

/** Notes how each of `parts` (name to selector) looks, frame by frame. */
const film = async (page: Page, parts: Record<string, string>) => {
    await page.evaluate(parts => {
        const frames: Record<string, unknown>[] = []
        const state = { frames, running: true }
        Object.assign(window, { filmed: state })

        const next = () => {
            if (!state.running) return
            frames.push(
                Object.fromEntries(
                    Object.entries(parts).map(([name, selector]) => {
                        const element = document.querySelector(selector)

                        return [
                            name,
                            element
                                ? {
                                      opacity: Number(
                                          getComputedStyle(element).opacity
                                      ),
                                      top: element.getBoundingClientRect().top,
                                  }
                                : undefined,
                        ]
                    })
                )
            )
            requestAnimationFrame(next)
        }
        next()
    }, parts)

    return () =>
        page.evaluate(() => {
            const { filmed } = window as unknown as {
                filmed: { frames: Frame[]; running: boolean }
            }
            filmed.running = false

            return filmed.frames
        })
}

const isFading = (look?: Look) =>
    !!look && look.opacity > 0.02 && look.opacity < 0.98

test.describe('with motion', () => {
    test.use({ contextOptions: { reducedMotion: 'no-preference' } })

    test.describe('in the admin area', () => {
        test.use({ storageState: storageState('superadmin') })

        test('a dialog and the gray behind it leave together', async ({
            page,
        }) => {
            await page.goto('/admin/roles')
            await page.getByRole('button', { name: 'Add role' }).click()
            const dialog = page.getByRole('dialog', { name: 'Add role' })
            await expect(dialog).toBeVisible()
            await page.waitForTimeout(400)

            const cut = await film(page, {
                dialog: '[data-slot=dialog-content]',
                scrim: '[data-slot=dialog-overlay]',
            })
            await dialog.getByRole('button', { name: 'Cancel' }).click()
            await expect(dialog).toBeHidden()

            const fading = (await cut()).filter(
                ({ dialog, scrim }) => isFading(dialog) && isFading(scrim)
            )
            expect(fading.length).toBeGreaterThan(0)
            for (const { dialog, scrim } of fading) {
                expect(Math.abs(dialog!.opacity - scrim!.opacity)).toBeLessThan(
                    0.1
                )
            }
        })

        test('a list of choices fades in over its field', async ({ page }) => {
            await page.goto('/account')
            const field = page.getByRole('combobox', { name: 'Language' })
            await expect(field).toBeVisible()

            const cut = await film(page, { list: '[data-slot=select-content]' })
            await field.click()
            await expect(page.getByRole('listbox')).toBeVisible()
            await page.waitForTimeout(300)

            // Without a fade its first frame is already solid.
            const [first] = (await cut()).filter(({ list }) => !!list)
            expect(first.list!.opacity).toBeLessThan(0.98)

            // It lies over the field, on the choice that is picked.
            const [choice, box] = await Promise.all([
                page.getByRole('option', { selected: true }).boundingBox(),
                field.boundingBox(),
            ])
            expect(
                Math.abs(
                    choice!.y + choice!.height / 2 - (box!.y + box!.height / 2)
                )
            ).toBeLessThan(3)
        })
    })

    test.describe('on a server', () => {
        test.use({ storageState: storageState('user') })

        test('a confirmation is never an empty card while it closes', async ({
            page,
        }) => {
            const { data } = await readJson(
                await page.request.get('/api/client/v1/servers')
            )
            const { uuid } = data.find(
                (item: { name: string }) => item.name === LIMITS_SERVER
            )
            await page.route(`**/api/client/v1/servers/${uuid}/state`, route =>
                route.fulfill({
                    json: {
                        data: {
                            powerState: 'running',
                            cpuUsed: 0.1,
                            memoryTotal: 2 ** 31,
                            memoryUsed: 2 ** 30,
                            uptime: 1000,
                            pendingPowerAction: null,
                        },
                    },
                })
            )
            await page.goto(`/servers/${uuid}`)
            await page.getByRole('button', { name: 'Restart' }).click()
            const card = page.getByRole('alertdialog')
            await expect(card).toBeVisible()
            await page.waitForTimeout(500)

            const cut = await film(page, {
                label: '[data-slot=trigger-confirm] > :nth-child(1)',
                content: '[data-slot=trigger-confirm] > :nth-child(2)',
            })
            await page.keyboard.press('Escape')
            await expect(card).toBeHidden()

            const frames = (await cut()).filter(({ label }) => !!label)
            expect(frames.some(({ content }) => isFading(content))).toBe(true)
            for (const { label, content } of frames) {
                expect(
                    Math.max(label!.opacity, content!.opacity)
                ).toBeGreaterThan(0.2)
            }
        })
    })
})

test.describe('with reduced motion, on a phone', () => {
    test.use({
        storageState: storageState('superadmin'),
        viewport: { width: 390, height: 844 },
    })

    test('a form fades where it stands, with the gray behind it', async ({
        page,
    }) => {
        await page.goto('/admin/roles')
        const open = page.getByRole('button', { name: 'Add role' })
        await expect(open).toBeVisible()

        const cut = await film(page, {
            sheet: '[data-slot=drawer-content]',
            scrim: '[data-slot=drawer-overlay]',
        })
        await open.click()
        const sheet = page.getByRole('dialog', { name: 'Add role' })
        await expect(sheet).toBeVisible()
        await page.waitForTimeout(400)
        await page.keyboard.press('Escape')
        await expect(sheet).toBeHidden()

        const frames = (await cut()).filter(({ sheet }) => !!sheet)
        expect(frames.some(({ sheet }) => isFading(sheet))).toBe(true)
        expect(
            new Set(frames.map(({ sheet }) => Math.round(sheet!.top))).size
        ).toBe(1)
        for (const { sheet, scrim } of frames) {
            expect(Math.abs(sheet!.opacity - scrim!.opacity)).toBeLessThan(0.1)
        }
    })
})
