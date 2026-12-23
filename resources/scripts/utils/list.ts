import { i18n } from '@lingui/core'

/** What goes between names in a list: `CPU, memory` in most languages, `CPU、内存` in Chinese. */
export const listSeparator = () => (i18n.locale.startsWith('zh') ? '、' : ', ')
