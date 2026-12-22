/**
 * The part of a server's query key that names the server. Links carry the short
 * uuid and the record carries the full one; both have to reach one cache entry,
 * or a poll through one never updates a page that reads the other. The short
 * form is the full one's first eight characters.
 */
export const serverKey = (uuid: string | undefined) => uuid?.slice(0, 8)
