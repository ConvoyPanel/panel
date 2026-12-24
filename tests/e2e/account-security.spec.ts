import { type Page, expect, test } from '@playwright/test'

import { signIn } from './support/auth'
import { customerServer } from './support/customer-server'
import { storageState, users } from './support/users'

const IPHONE =
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1'

test.describe('signed out', () => {
    test('a refused code makes room for the next one', async ({ page }) => {
        const sent: string[] = []
        await page.route('**/api/auth/second-factor', route =>
            route.fulfill({
                json: { authenticator: true, passkey: false, recovery: true },
            })
        )
        await page.route(
            '**/api/auth/authenticator/verify-challenge',
            route => {
                sent.push(route.request().postDataJSON().code)

                return route.fulfill({
                    status: 422,
                    json: { message: 'No', errors: { code: ['No'] } },
                })
            }
        )

        await page.goto('/auth/login/authenticator')
        const code = page.getByRole('textbox')
        await code.pressSequentially('111111')
        await expect(page.getByText("That code didn't work.")).toBeVisible()
        await expect(code).toHaveValue('')

        await page.keyboard.type('428059')
        await expect.poll(() => sent).toEqual(['111111', '428059'])
    })

    test('an invitation says who is signed in', async ({ page }) => {
        await page.route('**/api/auth/invite/*', route =>
            route.fulfill({
                json: {
                    data: {
                        name: 'Ada',
                        email: 'ada@e2e.test',
                        expiresAt: new Date(Date.now() + 86_400_000),
                    },
                },
            })
        )
        // Its own session, since this one is signed out below.
        await signIn(page, 'user')
        await page.goto('/auth/invite/token')

        const notice = page.getByText("You're signed in as")
        await expect(notice).toContainText(users.user)
        await expect(notice).toContainText('ada@e2e.test')

        await page
            .getByRole('button', { name: 'Sign out and continue' })
            .click()
        await expect(
            page.getByRole('heading', { name: 'Welcome, Ada' })
        ).toBeVisible()
        await expect(page.getByText(/characters/)).toBeVisible()
    })

    test('a panel without reset emails says who can reset a password', async ({
        page,
    }) => {
        await page.goto('/auth/login')
        await page.getByRole('button', { name: 'Forgot password?' }).click()
        await expect(
            page.getByText('Your provider can reset it for you.')
        ).toBeVisible()
    })
})

test.describe('signed in', () => {
    test.use({ storageState: storageState('user') })

    test('a phone is listed as one, on a tablet too', async ({ page }) => {
        await page.setViewportSize({ width: 800, height: 900 })
        await page.route('**/api/client/v1/account/sessions', route =>
            route.fulfill({
                json: {
                    data: [
                        {
                            id: 1,
                            ipAddress: '2001:db8:1234:5678:9abc:def0:1234:5678',
                            userAgent: IPHONE,
                            lastActiveAt: new Date(),
                            isCurrent: true,
                        },
                    ],
                },
            })
        )
        await page.goto('/account/security')

        const device = page.getByText('Chrome on iPhone')
        await expect(device).toBeVisible()
        // Nothing of the name is cut off, and the tag isn't over the address.
        expect(await device.evaluate(e => e.scrollWidth <= e.clientWidth)).toBe(
            true
        )
    })

    test('the authenticator app is set up on one screen', async ({ page }) => {
        await mockSetup(page)
        await page.emulateMedia({ colorScheme: 'dark' })
        await page.goto('/account/security')
        await page.getByRole('button', { name: 'Set up' }).click()

        const dialog = page.getByRole('dialog', {
            name: 'Set up authenticator app',
        })
        const code = dialog.locator('svg[data-qr]')
        await expect(code).toBeVisible()
        await expect(
            dialog.getByRole('button', { name: 'Copy Setup key' })
        ).toBeVisible()

        // A scanner needs white around the code, whatever the theme.
        const frame = code.locator('xpath=ancestor::div[2]')
        await expect(frame).toHaveCSS('background-color', 'rgb(255, 255, 255)')
        await expect(frame).toHaveCSS('padding-top', '16px')
    })

    test('a private key is caught before it is sent', async ({ page }) => {
        const server = await customerServer(page)
        await page.route('**/settings/auth', route =>
            route.fulfill({
                json: {
                    data: { sshKeys: [], username: null },
                },
            })
        )
        await page.goto(`/servers/${server.uuidShort}/security`)
        await page.getByRole('button', { name: 'Paste a key' }).click()

        const dialog = page.getByRole('dialog', { name: 'Paste a one-off key' })
        const field = dialog.getByLabel('Public key')
        await field.fill(
            '-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1r\n-----END OPENSSH PRIVATE KEY-----'
        )
        await dialog.getByRole('button', { name: 'Add key' }).click()
        await expect(dialog.getByText("That's a private key.")).toBeVisible()

        await field.fill('hello')
        await dialog.getByRole('button', { name: 'Add key' }).click()
        await expect(
            dialog.getByText("That isn't an SSH public key.")
        ).toBeVisible()
    })
})

/** The setup endpoints, so that the account keeps signing in with a password. */
const mockSetup = async (page: Page) => {
    await page.route('**/api/auth/identity', route =>
        route.fulfill({
            json: { confirmed: true, expires_in: 300, has_passkey: false },
        })
    )
    await page.route('**/account/authenticator/enable', route =>
        route.fulfill({ json: {} })
    )
    await page.route('**/account/authenticator/qr-code', route =>
        route.fulfill({
            json: {
                data: {
                    svg: '<svg data-qr="" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>',
                    url: 'otpauth://totp/Convoy:user',
                },
            },
        })
    )
    await page.route('**/account/authenticator/secret-key', route =>
        route.fulfill({ json: { data: { secret_key: 'ABCDEFGHIJKLMNOP' } } })
    )
}
