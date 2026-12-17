/**
 * Nameservers typed into one field, split on spaces or commas. Blank is none,
 * sent as null.
 */
export const parseNameservers = (value: string): string[] | null => {
    const list = value
        .split(/[\s,]+/)
        .map(entry => entry.trim())
        .filter(entry => entry.length > 0)

    return list.length > 0 ? list : null
}

export const formatNameservers = (list: string[] | null | undefined): string =>
    (list ?? []).join(' ')
