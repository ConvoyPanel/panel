/**
 * For a field that takes a machine's words rather than a person's: a hostname,
 * an address, a name typed back to confirm. A phone's keyboard otherwise
 * starts it with a capital and corrects it into a word.
 */
export const technicalInput = {
    autoCapitalize: 'none',
    autoCorrect: 'off',
    spellCheck: false,
} as const
