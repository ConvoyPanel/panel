/**
 * `Promise.allSettled` over a request per item, a few at a time: the browser
 * and the panel both choke on one for each of 400 servers at once.
 */
export const settleInTurn = async <T, R>(
    items: T[],
    run: (item: T) => Promise<R>,
    limit = 8
): Promise<PromiseSettledResult<R>[]> => {
    const results: PromiseSettledResult<R>[] = new Array(items.length)
    let next = 0

    const work = async () => {
        while (next < items.length) {
            const index = next++
            try {
                results[index] = {
                    status: 'fulfilled',
                    value: await run(items[index]),
                }
            } catch (reason) {
                results[index] = { status: 'rejected', reason }
            }
        }
    }
    await Promise.all(
        Array.from({ length: Math.min(limit, items.length) }, work)
    )

    return results
}

/** `items` in groups of at most `size`. */
export const chunk = <T>(items: T[], size: number): T[][] =>
    Array.from({ length: Math.ceil(items.length / size) }, (_, i) =>
        items.slice(i * size, (i + 1) * size)
    )
