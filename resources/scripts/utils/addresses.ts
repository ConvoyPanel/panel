/** Ranges the internet doesn't route to: RFC 1918, carrier-grade NAT, link-local and unique local IPv6. */
const privateRanges = [
    /^10\./,
    /^192\.168\./,
    /^172\.(1[6-9]|2\d|3[01])\./,
    /^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./,
    /^169\.254\./,
    /^f[cd][0-9a-f]{2}:/i,
    /^fe[89ab][0-9a-f]:/i,
]

export const isPrivateAddress = (ip: string) =>
    privateRanges.some(range => range.test(ip))

/** `203.0.113.24:20022`, with the brackets an IPv6 address needs. */
export const withPort = (host: string, port: number) =>
    host.includes(':') ? `[${host}]:${port}` : `${host}:${port}`
