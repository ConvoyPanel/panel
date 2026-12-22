import { Address, AddressState, AddressStateReason } from '@/types/address.ts'
import { cn } from '@/utils'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg } from '@lingui/core/macro'

export type AddressStateKind =
    | 'assigned'
    | 'reserved'
    | 'system'
    | 'migrating'
    | 'conflict'
    | 'available'

/**
 * The four states an operator sees, not the three the column stores: a system reservation is a
 * reserved row the panel made and nobody can release, so it reads as its own thing. Split exactly
 * the way the API counts and filters them.
 */
export const addressStateKind = (address: Address): AddressStateKind => {
    if (address.state === AddressState.Reserved) {
        if (address.stateReason === AddressStateReason.System) return 'system'
        if (address.stateReason === AddressStateReason.Migration)
            return 'migrating'
        if (address.stateReason === AddressStateReason.Conflict)
            return 'conflict'

        return 'reserved'
    }

    return address.state === AddressState.Assigned ? 'assigned' : 'available'
}

const TONES: Record<
    AddressStateKind,
    { pip: string; label: MessageDescriptor }
> = {
    assigned: { pip: 'bg-address-assigned', label: msg`Assigned` },
    reserved: { pip: 'bg-address-reserved', label: msg`Reserved` },
    /* Held by a migration in flight, not by anybody's decision, and it frees itself. Reads like a
       reservation because that is what it is; the word is what says it is temporary. */
    migrating: { pip: 'bg-address-reserved', label: msg`Migrating` },
    /* Two servers claim it and the panel refuses to pick. Danger, because unlike every other state
       here this one is a problem and needs a person. */
    conflict: { pip: 'bg-danger', label: msg`Conflict` },
    /* Neutral on purpose: network, broadcast and gateway are not anybody's decision, and colouring
       them like a hold invites a click that always fails. */
    system: { pip: 'bg-address-system', label: msg`System` },
    /* An outline rather than a fill, because free is the absence of a claim. */
    available: {
        pip: 'bg-background ring-1 ring-muted-foreground/60 ring-inset',
        label: msg`Available`,
    },
}

interface Props {
    kind: AddressStateKind
    /** Override the word. */
    children?: React.ReactNode
    className?: string
}

/**
 * An address's state as a 7px mark and its word, the way `StatusDot` shows a
 * server's power. The mark is the map cell's shape and colour, so the list,
 * the meter and the map read as one key. The word keeps the row's colour,
 * except Conflict, which someone has to act on.
 */
export const AddressStatePip = ({ kind }: { kind: AddressStateKind }) => (
    <span
        aria-hidden
        className={cn('size-[7px] shrink-0 rounded-[2px]', TONES[kind].pip)}
    />
)

const AddressStateLabel = ({ kind, children, className }: Props) => (
    <span
        className={cn(
            'inline-flex items-center gap-[7px] whitespace-nowrap',
            kind === 'conflict' && 'text-danger-text font-medium',
            className
        )}
    >
        <AddressStatePip kind={kind} />
        {children ?? i18n._(TONES[kind].label)}
    </span>
)

export default AddressStateLabel
