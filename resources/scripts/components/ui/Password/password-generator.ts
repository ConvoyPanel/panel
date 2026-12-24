/** What Generate makes, as last chosen in its menu. */
export interface PasswordRecipe {
    kind: 'random' | 'passphrase'
    length: number
    symbols: boolean
    /** Leaves out the characters that are easy to mix up. */
    distinct: boolean
    words: number
    separator: Separator
    capitals: boolean
    number: boolean
}

/*
 * Without a space. A server's password has to have a symbol, which a space
 * isn't, and Windows cuts one off either end.
 */
export const separators = ['-', '.', '_'] as const
export type Separator = (typeof separators)[number]

/** 20 random characters are 121 bits and five words 67: more than anybody can guess. */
export const defaultRecipe: PasswordRecipe = {
    kind: 'random',
    length: 20,
    symbols: true,
    distinct: true,
    words: 5,
    separator: '-',
    capitals: true,
    number: true,
}

/** 12 is the shortest an account's password may be. */
export const lengths = { min: 12, max: 64 }
export const wordCounts = { min: 4, max: 8 }

const within = (
    value: unknown,
    { min, max }: { min: number; max: number },
    otherwise: number
) =>
    typeof value === 'number' && Number.isInteger(value)
        ? Math.min(max, Math.max(min, value))
        : otherwise

/** A recipe read back from storage, with anything it can't be left at its default. */
export const toRecipe = (stored: unknown): PasswordRecipe => {
    const given = (
        stored && typeof stored === 'object' ? stored : {}
    ) as Partial<PasswordRecipe>
    const flag = (name: 'symbols' | 'distinct' | 'capitals' | 'number') =>
        typeof given[name] === 'boolean' ? given[name] : defaultRecipe[name]

    return {
        kind: given.kind === 'passphrase' ? 'passphrase' : 'random',
        length: within(given.length, lengths, defaultRecipe.length),
        symbols: flag('symbols'),
        distinct: flag('distinct'),
        words: within(given.words, wordCounts, defaultRecipe.words),
        separator: separators.includes(given.separator!)
            ? given.separator!
            : defaultRecipe.separator,
        capitals: flag('capitals'),
        number: flag('number'),
    }
}

/**
 * What the password is for. A server's needs an uppercase letter, a lowercase
 * letter, a number and a symbol (`App\Rules\Password`); an account's only
 * has to be long enough.
 */
export type PasswordUse = 'server' | 'account'

/** The settings with what this password can't go without. */
export const withRequired = (
    recipe: PasswordRecipe,
    use: PasswordUse
): PasswordRecipe =>
    use === 'server'
        ? { ...recipe, symbols: true, capitals: true, number: true }
        : recipe

const lower = 'abcdefghijklmnopqrstuvwxyz'
const upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
const digits = '0123456789'
// Nothing a shell, a config file or Windows' setup trips over.
const symbols = '!#%*+-=?@^_'
const alike = /[0O1lI]/g

/** bcrypt takes 72 bytes of an account's password, which eight long words can pass. */
const MAX_LENGTH = 72

/** The random numbers behind one password. */
export type Draws = (name: string, below: number) => number

/**
 * Each number is drawn once and kept, so moving a slider makes a password
 * longer or shorter instead of replacing it.
 */
export const newDraws = (): Draws => {
    const drawn = new Map<string, number>()

    return (name, below) => {
        // The top of the range that doesn't divide evenly would favor the
        // first choices, so a number from there is drawn again.
        const fair = Math.floor(2 ** 32 / below) * below

        for (let again = 0; ; again++) {
            const key = `${name}:${again}`
            let value = drawn.get(key)

            if (value === undefined) {
                value = crypto.getRandomValues(new Uint32Array(1))[0]!
                drawn.set(key, value)
            }
            if (value < fair) return value % below
        }
    }
}

const randomPassword = (recipe: PasswordRecipe, draws: Draws) => {
    const kinds = [lower, upper, digits]
        .map(set => (recipe.distinct ? set.replace(alike, '') : set))
        .concat(recipe.symbols ? symbols : [])
    const letters = kinds[0]! + kinds[1]!
    const all = kinds.join('')

    // At least one of each kind among the first twelve, so that a shorter or
    // longer one from the same draws has them too. Another try, rather than
    // putting the missing one in: that would make some places predictable.
    for (let attempt = 0; ; attempt++) {
        const password = Array.from({ length: recipe.length }, (_, index) => {
            // A letter first: Windows' setup can't read some symbols there.
            const set = index === 0 ? letters : all

            return set[draws(`${attempt}.${index}`, set.length)]!
        })
        const start = password.slice(0, 12)

        if (kinds.every(kind => start.some(one => kind.includes(one))))
            return password.join('')
    }
}

const passphrase = (
    recipe: PasswordRecipe,
    draws: Draws,
    wordlist: readonly string[]
) => {
    for (let attempt = 0; ; attempt++) {
        const words = Array.from({ length: recipe.words }, (_, index) => {
            const word =
                wordlist[draws(`${attempt}.word.${index}`, wordlist.length)]!

            return recipe.capitals
                ? word.charAt(0).toUpperCase() + word.slice(1)
                : word
        })
        // 2 to 9, which don't look like a letter.
        const number = recipe.number ? String(2 + draws('number', 8)) : ''
        const password = words.join(recipe.separator) + number

        if (password.length <= MAX_LENGTH) return password
    }
}

export const makePassword = async (recipe: PasswordRecipe, draws: Draws) =>
    recipe.kind === 'passphrase'
        ? passphrase(
              recipe,
              draws,
              (await import('./eff-large-wordlist.ts')).default
          )
        : randomPassword(recipe, draws)
