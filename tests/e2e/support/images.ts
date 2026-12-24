import type { Page } from '@playwright/test'

import { readJson } from './api'

/** The seeded image has no build, so it can't be picked. This gives it one. */
export const giveImagesABuild = (page: Page, image: object = {}) =>
    page.route(
        url => /\/image-groups\/[^/]+\/images$/.test(url.pathname),
        async route => {
            const response = await route.fetch()
            const { data } = await readJson(response)

            await route.fulfill({
                response,
                json: {
                    data: data.map((definition: object) => ({
                        ...definition,
                        ...image,
                        latestVersion: {
                            uuid: crypto.randomUUID(),
                            version: '1.0.0',
                            disks: [],
                            size: 0,
                            minimumDisk: 0,
                            source: 'manual',
                            isActive: true,
                            builtAt: null,
                        },
                    })),
                },
            })
        }
    )
