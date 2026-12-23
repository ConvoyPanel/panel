import { AddressStateKind } from '@/features/ipam/components/AddressStateLabel.tsx'

/** `ungenerated` is an address that isn't in the block yet, because the block generates its own ahead of time. */
export type AddressMapState = AddressStateKind | 'ungenerated'

/** One cell of the address map. */
export interface AddressMapUnit {
    state: AddressMapState
    ip: string
    /** Null while the address has no row. */
    addressId: number | null
    serverName: string | null
    note: string | null
}

/** Which part of a block the map shows, when the block is too large to draw whole. */
export interface AddressMapWindow {
    /** The first address of the part before this one. */
    previous: string | null
    /** The first address of the part after this one. */
    next: string | null
    /** The first address of the lowest few parts with something in use. */
    inUse: string[]
}

export interface AddressMap {
    /** Null when the whole block is drawn. */
    window: AddressMapWindow | null
    /** The lowest free address in the block, or null when it's full. */
    nextFree: string | null
    units: AddressMapUnit[]
    /** What a search found, which can reach past `units`. Null without one. */
    match: AddressMapUnit[] | null
}
