import { Page, expect } from '@playwright/test'

import { Account, PASSWORD, users } from './users'

/** Fills in the sign-in page that is already open. */
export const submitSignIn = async (page: Page, account: Account) => {
    await page.getByLabel('Email').fill(users[account])
    await page.getByLabel('Password').fill(PASSWORD)
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page).not.toHaveURL(/\/auth\//)
}

export const signIn = async (page: Page, account: Account) => {
    await page.goto('/auth/login')
    await submitSignIn(page, account)
}
