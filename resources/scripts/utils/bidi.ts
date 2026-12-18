/**
 * A name set off from the text around it, for places that take a string: the
 * document title, toasts, dialog titles. U+2068 and U+2069 do what `<bdi>` does
 * in markup, so an override inside the name can't reverse the words after it,
 * and a name in Arabic still reads right to left. In JSX, use `<bdi>` instead.
 *
 * Isolates already in the name are dropped: an unmatched one would end the
 * wrapper early. The panel refuses all of these characters in new names, but
 * older ones may still have them.
 */
export const isolate = (text: string): string =>
    text === '' ? '' : `\u2068${text.replace(/[\u2066-\u2069]/g, '')}\u2069`
