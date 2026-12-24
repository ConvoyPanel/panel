export interface Passkey {
    id: number
    name: string
    lastUsedAt: Date | null
    createdAt: Date
    /** The address it was made at, if the panel has moved since. It works only there. */
    formerAddress: string | null
}

export interface SSHKey {
    id: number
    name: string
    publicKey: string
    createdAt: Date
}
