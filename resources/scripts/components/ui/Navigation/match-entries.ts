export interface Searchable {
    label: string
    detail?: string
    /** Other words for it, which count for less than its name. */
    keywords?: string
}

const plain = (text: string) =>
    text.normalize('NFKD').replace(/\p{M}/gu, '').toLocaleLowerCase()

const escape = (text: string) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')

/** Whether a word in the text starts with the term. */
const startsWord = (text: string, term: string) =>
    new RegExp(`(?:^|[^\\p{L}\\p{N}])${escape(term)}`, 'u').test(text) ||
    // Chinese and Japanese are written without spaces between words.
    (/[\u3040-\u30ff\u3400-\u9fff]/.test(term) && text.includes(term))

/** Lower is better; null is no match. */
const rank = (
    { label, detail = '', keywords = '' }: Searchable,
    term: string
) => {
    const name = plain(label)

    if (name.startsWith(term)) return 0
    if (startsWord(name, term)) return 1
    if (startsWord(plain(`${detail} ${keywords}`), term)) return 2

    return null
}

/**
 * How well an entry fits a search: lower is better, null is no match. Every word
 * of the search has to start a word of the entry; letters that merely appear in
 * the same order aren't a match.
 */
export const matchScore = (entry: Searchable, search: string) => {
    let score = 0

    for (const term of plain(search).split(/\s+/).filter(Boolean)) {
        const found = rank(entry, term)

        if (found === null) return null

        score += found
    }

    return score
}

/** The entries a search is for, best first. */
const matchEntries = <T extends Searchable>(entries: T[], search: string) =>
    entries
        .map(entry => ({ entry, score: matchScore(entry, search) }))
        .filter(match => match.score !== null)
        .sort((a, b) => a.score! - b.score!)
        .map(({ entry }) => entry)

export default matchEntries
