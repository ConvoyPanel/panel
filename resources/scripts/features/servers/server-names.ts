import { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { i18n } from '@lingui/core'
import { plural } from '@lingui/core/macro'

const MAX_NAMES = 10

/** "web-01, web-02, db-01, and 4 more", in the reader's language. */
export const listServerNames = (servers: Server[]): string => {
    const names = servers
        .slice(0, MAX_NAMES)
        .map(server => isolate(server.name))
    const rest = servers.length - names.length

    return new Intl.ListFormat(i18n.locale).format(
        rest > 0
            ? [...names, plural(rest, { one: '# more', other: '# more' })]
            : names
    )
}
