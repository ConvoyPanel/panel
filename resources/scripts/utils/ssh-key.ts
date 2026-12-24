import { t } from '@lingui/core/macro'

/** The algorithms App\Rules\SshPublicKey takes. */
const algorithms = [
    'ssh-rsa',
    'ssh-ed25519',
    'ssh-dss',
    'ecdsa-sha2-nistp256',
    'ecdsa-sha2-nistp384',
    'ecdsa-sha2-nistp521',
    'sk-ssh-ed25519@openssh.com',
    'sk-ecdsa-sha2-nistp256@openssh.com',
]

/** Whether a line is an algorithm and a blob that names the same algorithm. */
const isPublicKey = (line: string): boolean => {
    const [algorithm, blob] = line.trim().split(/\s+/)
    if (!algorithm || !blob || !algorithms.includes(algorithm)) return false

    try {
        const decoded = atob(blob)
        // Four bytes of length, then the name.
        return decoded.slice(4, 4 + algorithm.length) === algorithm
    } catch {
        return false
    }
}

/** The keys in a pasted text, one to a line. */
export const sshKeyLines = (text: string): string[] =>
    text
        .split('\n')
        .map(line => line.trim())
        .filter(line => line.length > 0)

/**
 * What is wrong with pasted public keys, or null. The private key is named: it
 * sits in the same folder under almost the same name, and it must not be sent.
 */
export const sshKeyProblem = (text: string): string | null => {
    if (/PRIVATE KEY-----|PuTTY-User-Key-File/.test(text)) {
        return t`That's a private key. Paste the contents of the .pub file instead.`
    }

    const lines = sshKeyLines(text)
    const wrong = lines.findIndex(line => !isPublicKey(line))
    if (wrong === -1) return null

    const position = wrong + 1

    return lines.length > 1
        ? t`Line ${position} isn't an SSH public key. Each key is one line that starts with ssh-ed25519 or ssh-rsa.`
        : t`That isn't an SSH public key. It's one line that starts with ssh-ed25519 or ssh-rsa.`
}
