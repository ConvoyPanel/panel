import {
    fullAddress,
    shortAddress,
    systemAddressLabel,
} from '@/features/ipam/addressLabel.ts'
import { getAddressMap } from '@/features/ipam/blocks/addresses/api.ts'
import { AddressBlock } from '@/types/address-block.ts'
import {
    AddressMap as AddressMapPayload,
    AddressMapState,
    AddressMapUnit,
} from '@/types/address-map.ts'
import { cn } from '@/utils'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconChevronLeft, IconChevronRight } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import {
    Fragment,
    KeyboardEvent,
    PointerEvent,
    memo,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import { Button } from '@/components/ui/Button'
import { SearchInput } from '@/components/ui/Input'
import { Toggle } from '@/components/ui/Toggle'

/** Cells between two row labels. A wide map puts two of these on a line. */
const GROUP = 16

const CELL_TONES: Record<AddressMapState, string> = {
    assigned: 'bg-address-assigned',
    reserved: 'bg-address-reserved',
    /* Hatched, not just neutral: network, broadcast and gateway are structural. The texture says
       "not a color you can act on" before the reader has hovered anything. */
    system: 'bg-address-system [background-image:repeating-linear-gradient(45deg,color-mix(in_oklab,var(--foreground)_22%,transparent)_0_2px,transparent_2px_4px)]',
    /* Held by a migration in flight: the same color as a reservation, because that is the state
       the row is in, and the legend word is what says it is temporary. */
    migrating: 'bg-address-reserved',
    /* Two servers claim it. The one cell on the map that means "come and look at this". */
    conflict: 'bg-destructive',
    available: 'bg-background ring-muted-foreground/30 ring-1 ring-inset',
    /* Fainter than free, because the difference matters: free is an address the allocator can
       hand out now, ungenerated is one that does not exist yet. */
    ungenerated: 'bg-muted',
}

export const STATE_LABELS: Record<AddressMapState, MessageDescriptor> = {
    assigned: msg`Assigned`,
    reserved: msg`Reserved`,
    system: msg`System`,
    migrating: msg`Migrating`,
    conflict: msg`Conflict`,
    available: msg`Free`,
    ungenerated: msg`Not generated`,
}

/** The states the server can filter on — the same four tokens `filter[state]` accepts. */
const FILTERS: AddressMapState[] = [
    'assigned',
    'reserved',
    'system',
    'available',
]

/**
 * The state an address is counted and filtered under. One held for a move, or
 * claimed by two servers, is reserved, as in the list and the block's counts.
 */
const filterOf = (state: AddressMapState): AddressMapState =>
    state === 'migrating' || state === 'conflict' ? 'reserved' : state

const describe = (unit: AddressMapUnit, block: AddressBlock) =>
    [
        fullAddress(block, unit.ip),
        unit.state === 'system'
            ? systemAddressLabel(block, unit.ip)
            : i18n._(STATE_LABELS[unit.state]),
        unit.serverName ?? unit.note,
    ]
        .filter(Boolean)
        .join(' · ')

interface CellProps {
    unit: AddressMapUnit
    index: number
    label: string
    selected: boolean
    previewing: boolean
    dimmed: boolean
    /** The one cell Tab stops on. The arrow keys move from there. */
    isTabStop: boolean
}

/** Memoized: a drag redraws the map at every cell it crosses, and a map can have 4,096 of them. */
const Cell = memo(
    ({
        unit,
        index,
        label,
        selected,
        previewing,
        dimmed,
        isTabStop,
    }: CellProps) => (
        <button
            type={'button'}
            data-index={index}
            title={label}
            aria-label={label}
            aria-pressed={selected}
            aria-disabled={unit.state === 'system' || undefined}
            tabIndex={isTabStop ? 0 : -1}
            className={cn(
                // The 3px gap between cells belongs to them, so there are no dead spots.
                'relative aspect-square rounded-xs transition-opacity after:absolute after:-inset-0.5',
                'focus-visible:ring-ring/50 focus-visible:ring-2 focus-visible:outline-none',
                CELL_TONES[unit.state],
                unit.state === 'system' ? 'cursor-default' : 'hover:opacity-70',
                dimmed && 'opacity-20',
                /* Outside the cell, not inset: at 14px an inset ring eats the fill and a selected
                   amber cell stops reading as amber. */
                (selected || previewing) &&
                    'ring-foreground z-10 ring-2 ring-offset-1',
                previewing && 'opacity-80'
            )}
        />
    )
)
Cell.displayName = 'Cell'

interface Props {
    block: AddressBlock
    map: AddressMapPayload
    /** Shows the part of a large block this address is in. */
    onMove: (at: string) => void
    /** What a search found, with the part of the block it's in. */
    onFound: (map: AddressMapPayload) => void
    selection: AddressMapUnit[]
    onSelectionChange: (units: AddressMapUnit[]) => void
    /**
     * The state filter, shared with the list's faceted filter so the two views are one filter and
     * two renderings rather than two filters that quietly disagree.
     */
    stateFilter: string[]
    onStateFilterChange: (states: string[]) => void
}

/**
 * The block's address space as one cell per unit.
 *
 * A table can tell you what an address is; it cannot show you that .88–.90 came free in the middle
 * of an otherwise full /24, which is the question a subnet is usually opened with. A block too
 * large to draw whole is drawn a part at a time.
 *
 * Selection is what makes it more than a picture. Click takes one address, drag takes the run
 * under the pointer, shift-click takes the run from the last click. The selection holds addresses
 * rather than rows, so it can include ones that don't have a row yet, and it survives moving to
 * another part of the block.
 */
const AddressMap = ({
    block,
    map,
    onMove,
    onFound,
    selection,
    onSelectionChange,
    stateFilter,
    onStateFilterChange,
}: Props) => {
    const { units, window: part } = map
    const grid = useRef<HTMLDivElement>(null)
    const [query, setQuery] = useState('')
    const [anchor, setAnchor] = useState<string | null>(null)
    const [tabStop, setTabStop] = useState(0)
    const [drag, setDrag] = useState<{ from: number; to: number } | null>(null)
    // What the window's listeners read, so a move doesn't have to subscribe them again.
    const dragRef = useRef<{ from: number; to: number } | null>(null)

    const selected = useMemo(
        () => new Set(selection.map(unit => unit.ip)),
        [selection]
    )
    const labels = useMemo(
        () => units.map(unit => describe(unit, block)),
        [units, block]
    )
    const filtering = stateFilter.length > 0

    const counts = useMemo(() => {
        const tally: Record<string, number> = {}

        for (const unit of units) {
            const state = filterOf(unit.state)
            tally[state] = (tally[state] ?? 0) + 1
        }

        return tally
    }, [units])

    const search = useMutation({
        mutationFn: (find: string) =>
            getAddressMap(block.addressBlockGroupId, block.id, { find }),
        onSuccess: found => {
            onFound(found)
            setAnchor(found.match?.[0]?.ip ?? null)
        },
    })
    const searchError = search.isError
        ? ((
              search.error as {
                  response?: { data?: { errors?: { find?: string[] } } }
              }
          ).response?.data?.errors?.find?.[0] ?? t`Couldn't search this block`)
        : null

    const selectBetween = (from: number, to: number) => {
        const added = units
            .slice(Math.min(from, to), Math.max(from, to) + 1)
            .filter(unit => unit.state !== 'system' && !selected.has(unit.ip))

        if (added.length) onSelectionChange([...selection, ...added])
    }

    const toggle = (index: number, extend: boolean) => {
        const unit = units[index]

        if (!unit || unit.state === 'system') return

        const from = extend ? units.findIndex(({ ip }) => ip === anchor) : -1

        setTabStop(index)

        // Shift with nothing clicked before it on this part has no run to take: a plain click.
        if (from !== -1) return selectBetween(from, index)

        setAnchor(unit.ip)
        onSelectionChange(
            selected.has(unit.ip)
                ? selection.filter(({ ip }) => ip !== unit.ip)
                : [...selection, unit]
        )
    }

    /*
     * A drag ends wherever the pointer is released, so the window is what listens. The cell under
     * the pointer is looked up rather than told by its own events, because a touch keeps sending
     * them to the cell it started on.
     */
    const release = useRef<(event: globalThis.PointerEvent) => void>(() => {})

    release.current = event => {
        const range = dragRef.current

        dragRef.current = null
        setDrag(null)

        if (!range) return
        if (range.from === range.to) return toggle(range.to, event.shiftKey)

        setAnchor(units[range.from]?.ip ?? null)
        setTabStop(range.to)
        selectBetween(range.from, range.to)
    }

    useEffect(() => {
        const move = (event: globalThis.PointerEvent) => {
            if (!dragRef.current) return

            const cell = document
                .elementFromPoint(event.clientX, event.clientY)
                ?.closest<HTMLElement>('[data-index]')

            if (!cell || !grid.current?.contains(cell)) return

            const to = Number(cell.dataset.index)

            if (to === dragRef.current.to) return

            dragRef.current = { ...dragRef.current, to }
            setDrag(dragRef.current)
        }
        const finish = (event: globalThis.PointerEvent) =>
            release.current(event)
        // The browser took the touch to scroll the page.
        const cancel = () => {
            dragRef.current = null
            setDrag(null)
        }

        window.addEventListener('pointermove', move)
        window.addEventListener('pointerup', finish)
        window.addEventListener('pointercancel', cancel)

        return () => {
            window.removeEventListener('pointermove', move)
            window.removeEventListener('pointerup', finish)
            window.removeEventListener('pointercancel', cancel)
        }
    }, [])

    const indexOf = (target: EventTarget) => {
        const cell = (target as HTMLElement).closest<HTMLElement>(
            '[data-index]'
        )

        return cell ? Number(cell.dataset.index) : null
    }

    const startDrag = (event: PointerEvent) => {
        const index = indexOf(event.target)

        if (index === null || event.button !== 0) return

        dragRef.current = { from: index, to: index }
    }

    const navigate = (event: KeyboardEvent) => {
        const index = indexOf(event.target)

        if (index === null) return

        if (event.key === ' ' || event.key === 'Enter') {
            event.preventDefault()

            return toggle(index, event.shiftKey)
        }

        const cells =
            grid.current!.querySelectorAll<HTMLElement>('[data-index]')
        const top = cells[0]!.offsetTop
        const wrapped = [...cells].findIndex(cell => cell.offsetTop !== top)
        const columns = wrapped === -1 ? cells.length : wrapped
        const step = {
            ArrowLeft: -1,
            ArrowRight: 1,
            ArrowUp: -columns,
            ArrowDown: columns,
        }[event.key]

        if (!step) return

        event.preventDefault()
        const next = index + step

        if (!units[next]) return

        setTabStop(next)
        cells[next]!.focus()

        if (event.shiftKey) {
            const from = units.findIndex(({ ip }) => ip === anchor)

            if (from === -1) setAnchor(units[index]!.ip)
            selectBetween(from === -1 ? index : from, next)
        }
    }

    const toggleFilter = (state: AddressMapState) =>
        onStateFilterChange(
            stateFilter.includes(state)
                ? stateFilter.filter(entry => entry !== state)
                : [...stateFilter, state]
        )

    const inDrag = (index: number) =>
        drag !== null &&
        drag.from !== drag.to &&
        units[index]!.state !== 'system' &&
        index >= Math.min(drag.from, drag.to) &&
        index <= Math.max(drag.from, drag.to)

    const first = units[0]!.ip
    const firstLabel = shortAddress(block, first)
    const lastLabel = shortAddress(block, units[units.length - 1]!.ip)
    const isElsewhere = part?.inUse.some(ip => ip !== first)

    return (
        <div className={'flex flex-col gap-3'}>
            <div className={'flex flex-wrap items-center gap-2'}>
                <form
                    noValidate
                    className={'flex w-full items-center gap-2 sm:w-auto'}
                    onSubmit={event => {
                        event.preventDefault()
                        if (query.trim()) search.mutate(query)
                    }}
                >
                    <SearchInput
                        className={'min-w-0 flex-1 sm:w-[260px]'}
                        placeholder={t`Address, range or server`}
                        value={query}
                        onChange={event => {
                            setQuery(event.target.value)
                            if (search.isError) search.reset()
                        }}
                        aria-invalid={search.isError || undefined}
                        autoComplete={'off'}
                        autoCapitalize={'off'}
                        spellCheck={false}
                        enterKeyHint={'go'}
                    />
                    <Button
                        type={'submit'}
                        variant={'outline'}
                        loading={search.isPending}
                    >
                        <Trans>Find</Trans>
                    </Button>
                </form>
                {part && isElsewhere && (
                    <div
                        className={
                            'text-hint text-muted-foreground flex flex-wrap items-center gap-1'
                        }
                    >
                        <span className={'mr-1'}>
                            <Trans>In use near</Trans>
                        </span>
                        {part.inUse.map(ip => (
                            <Button
                                key={ip}
                                size={'sm'}
                                variant={ip === first ? 'outline' : 'ghost'}
                                aria-pressed={ip === first}
                                className={'tabular-nums'}
                                onClick={() => onMove(ip)}
                            >
                                {shortAddress(block, ip)}
                            </Button>
                        ))}
                    </div>
                )}
            </div>
            {searchError && (
                <p role={'alert'} className={'text-danger-text text-hint'}>
                    {searchError}
                </p>
            )}

            <div
                className={
                    'flex flex-wrap items-center justify-between gap-x-4 gap-y-2'
                }
            >
                {/* The key doubles as the state filter, shared with the list's,
                    so it is a row of toggles rather than a static legend. */}
                <div className={'-ml-2.5 flex flex-wrap items-center gap-1'}>
                    {FILTERS.map(state => (
                        <Toggle
                            key={state}
                            size={'sm'}
                            pressed={stateFilter.includes(state)}
                            onPressedChange={() => toggleFilter(state)}
                            className={'gap-2'}
                        >
                            <span
                                aria-hidden
                                className={cn(
                                    'size-[7px] rounded-[2px]',
                                    CELL_TONES[state]
                                )}
                            />
                            {i18n._(STATE_LABELS[state])}
                            {/* Only of what's drawn, so a part of a block doesn't count. */}
                            {!part && (
                                <span className={'text-faint tabular-nums'}>
                                    {i18n.number(counts[state] ?? 0)}
                                </span>
                            )}
                        </Toggle>
                    ))}
                    {filtering && (
                        <Button
                            variant={'ghost'}
                            size={'sm'}
                            onClick={() => onStateFilterChange([])}
                        >
                            <Trans>Reset</Trans>
                        </Button>
                    )}
                </div>
                {part && (
                    <div
                        className={
                            'text-hint text-muted-foreground flex items-center gap-2 tabular-nums'
                        }
                    >
                        {firstLabel} – {lastLabel}
                        <Button
                            size={'icon-sm'}
                            variant={'outline'}
                            aria-label={t`Previous addresses`}
                            disabled={!part.previous}
                            onClick={() =>
                                part.previous && onMove(part.previous)
                            }
                        >
                            <IconChevronLeft
                                aria-hidden
                                className={'size-4 rtl:rotate-180'}
                            />
                        </Button>
                        <Button
                            size={'icon-sm'}
                            variant={'outline'}
                            aria-label={t`Next addresses`}
                            disabled={!part.next}
                            onClick={() => part.next && onMove(part.next)}
                        >
                            <IconChevronRight
                                aria-hidden
                                className={'size-4 rtl:rotate-180'}
                            />
                        </Button>
                    </div>
                )}
            </div>

            {/* Tall maps scroll in their own box so the page body never grows past the card.
                `clip-slack` pads the clip box so a selected cell's ring, which sits outside the
                cell, is not shaved off at the container's edge; see docs/card-design.md. */}
            <div className={'clip-slack max-h-[28rem] overflow-auto'}>
                <div
                    ref={grid}
                    role={'group'}
                    aria-label={t`Addresses`}
                    onPointerDown={startDrag}
                    onKeyDown={navigate}
                    onClick={event => {
                        // Only a click with no pointer behind it, such as a screen reader's. The
                        // pointer's own are handled as they're released.
                        const index = indexOf(event.target)

                        if (event.detail === 0 && index !== null) {
                            toggle(index, event.shiftKey)
                        }
                    }}
                    className={cn(
                        'grid items-center justify-start gap-[3px] select-none',
                        // A finger can still scroll the page up and down from here.
                        'touch-pan-y [-webkit-touch-callout:none]',
                        'grid-cols-[auto_repeat(16,minmax(0,1.375rem))] @3xl:grid-cols-[auto_repeat(32,0.875rem)]'
                    )}
                >
                    {units.map((unit, index) => (
                        <Fragment key={unit.ip}>
                            {index % GROUP === 0 && (
                                <span
                                    className={cn(
                                        'text-meta text-muted-foreground pr-2 whitespace-nowrap tabular-nums',
                                        index % (GROUP * 2) !== 0 &&
                                            '@3xl:hidden'
                                    )}
                                >
                                    {shortAddress(block, unit.ip)}
                                </span>
                            )}
                            <Cell
                                unit={unit}
                                index={index}
                                label={labels[index]!}
                                selected={selected.has(unit.ip)}
                                previewing={inDrag(index)}
                                dimmed={
                                    filtering &&
                                    !stateFilter.includes(filterOf(unit.state))
                                }
                                isTabStop={
                                    index ===
                                    Math.min(tabStop, units.length - 1)
                                }
                            />
                        </Fragment>
                    ))}
                </div>
            </div>
        </div>
    )
}

export default AddressMap
