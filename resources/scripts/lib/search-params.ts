/**
 * How the router reads and writes the URL's search params: as the text they
 * are. Its own parser reads them as JSON, so a search for `109` came back as a
 * number, and `1e3` as 1000.
 */
export const parseSearch = (search: string): Record<string, string> =>
    Object.fromEntries(new URLSearchParams(search))

export const stringifySearch = (search: Record<string, unknown>): string => {
    const params = new URLSearchParams()

    for (const [key, value] of Object.entries(search)) {
        if (value !== undefined && value !== null) {
            params.set(key, String(value))
        }
    }

    const text = params.toString()

    return text === '' ? '' : `?${text}`
}
