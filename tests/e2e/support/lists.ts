import { Page } from '@playwright/test'

/**
 * Serves the Users list with `count` made-up accounts around the real ones,
 * which are repeated under other names, so a list can be longer than the
 * window. `last` is the email of the real account that closes the first page.
 */
export const fillUsers = (page: Page, count: number, last: string) =>
    page.route(/\/api\/admin\/users\?/, async route => {
        const response = await route.fetch()
        const { items } = await response.json()
        const query = new URL(route.request().url()).searchParams
        const current = Number(query.get('page') ?? 1)
        const perPage = 20
        const real = items.find(
            (user: { email: string }) => user.email === last
        )

        await route.fulfill({
            json: {
                items: Array.from({ length: perPage }, (_, index) => {
                    const number = (current - 1) * perPage + index + 1

                    return number === perPage && real
                        ? real
                        : {
                              ...items[0],
                              id: 1000 + number,
                              name: `Account ${number}`,
                              email: `account-${number}@e2e.test`,
                          }
                }),
                pagination: {
                    total: count,
                    count: perPage,
                    perPage,
                    currentPage: current,
                    totalPages: Math.ceil(count / perPage),
                },
            },
        })
    })
