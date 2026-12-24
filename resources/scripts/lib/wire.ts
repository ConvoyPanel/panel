/**
 * The names in the API are snake_case, the ones in the panel's own code are
 * camelCase. `lib/axios.ts` converts every answer here, so nothing else has to
 * know. A request is written in the API's names where it is sent.
 */

/**
 * Properties whose keys are data: a tag, a node's name, a setting of Proxmox, a
 * field of a form. Such an object is left as it came. A list under the same
 * name is an ordinary list.
 *
 * `tests/Feature/Api/SnakeCaseTest.php` compares this with the Data classes.
 */
const KEYED_BY_DATA = new Set([
    'blockProperties',
    'clusterFlagProperties',
    'effectiveHardware',
    'errors',
    'flagProperties',
    'hardware',
    'lifecycles',
    'options',
    'payload',
    'properties',
    'provisionerFields',
])

export const toCamelCase = (name: string): string =>
    name.replace(/_([a-z0-9])/g, (_, letter: string) => letter.toUpperCase())

export const toSnakeCase = (name: string): string =>
    name.replace(/[A-Z]/g, letter => `_${letter.toLowerCase()}`)

const isPlainObject = (value: unknown): value is Record<string, unknown> =>
    Object.prototype.toString.call(value) === '[object Object]'

/** An answer with the names the panel's code has for it. */
export const fromWire = (value: unknown): unknown => {
    if (Array.isArray(value)) return value.map(fromWire)
    if (!isPlainObject(value)) return value

    return Object.fromEntries(
        Object.entries(value).map(([key, item]) => {
            const name = toCamelCase(key)

            return [
                name,
                KEYED_BY_DATA.has(name) && isPlainObject(item)
                    ? item
                    : fromWire(item),
            ]
        })
    )
}
