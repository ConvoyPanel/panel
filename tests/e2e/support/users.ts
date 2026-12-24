/** Mirrors database/seeders/E2eSeeder.php. */
export const PASSWORD = 'password'

export const users = {
    superadmin: 'admin@e2e.test',
    user: 'user@e2e.test',
    guest: 'guest@e2e.test',
    // The limited roles the panel comes with.
    support: 'support@e2e.test',
    billing: 'billing@e2e.test',
    network: 'network@e2e.test',
} as const

export type Account = keyof typeof users

export const storageState = (account: Account) =>
    `tests/e2e/.auth/${account}.json`

/** Prefix the seeder clears, so roles a run creates don't pile up. */
export const ROLE_PREFIX = 'E2E '

export const UPLOAD_GROUP = 'E2E Uploads'

export const UPLOAD_IMAGE = 'E2E Upload Target'

/** A server whose limits all start off; the seeder resets them each run. */
export const LIMITS_SERVER = 'E2E Limits'

/** A node with one storage and one bridge. Nothing answers there. */
export const BUILD_NODE = 'E2E Node'

/** Passkey renames the seeder records for the superadmin, `[from, to]`. */
export const BIDI_RENAMES = {
    arabic: ['مفتاحي', 'E2E work key'],
    // An unclosed right-to-left override, which the panel now refuses in a new name.
    override: ['E2E \u202Eyek', 'E2E key 2'],
} as const
