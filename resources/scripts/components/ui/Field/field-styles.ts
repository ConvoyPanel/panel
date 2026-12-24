/*
 * The surface every text field shares: Input, Textarea, the Select trigger,
 * InputGroup, the tags field and a picker's trigger (Components board,
 * "Fields"). Kept as plain class strings so a primitive that is not an
 * `<input>` can wear the same edge without inheriting an input's layout.
 *
 * - Rest: white with the 20% ring and a 1px drop (`shadow-card`). The ring is a
 *   box-shadow, not a border, so a 36px field is 36px of content and the ring
 *   sits outside it, the way the boards draw it.
 * - Focus: 1px focus blue plus a 4px halo at 16% (`shadow-focus`).
 * - Invalid: the same shape in the danger red, halo at 12%. Shown at rest, not
 *   only on focus, so a rejected field is findable after a failed submit.
 * - Off (disabled): field-off fill with a hairline inset and faint text.
 *
 * Dark keeps nova's `bg-input/30` fill: on a dark card a field needs its own
 * fill to read as fillable.
 */

/** Fill, ring and radius at rest. */
export const fieldSurface =
    'rounded-control bg-background shadow-card dark:bg-input/30'

/** The focus ring, for an element that takes focus itself. */
export const fieldFocus = 'outline-none focus-visible:shadow-focus'

/** The focus ring, for a wrapper whose descendant takes focus. */
export const fieldFocusWithin = 'focus-within:shadow-focus'

/** Danger ring for `aria-invalid` on the element itself. */
export const fieldInvalid =
    'aria-invalid:shadow-[0_0_0_1px_var(--danger),0_0_0_4px_color-mix(in_srgb,var(--danger)_12%,transparent)]'

/** Danger ring for a wrapper holding an `aria-invalid` control. */
export const fieldInvalidWithin =
    'has-aria-invalid:shadow-[0_0_0_1px_var(--danger),0_0_0_4px_color-mix(in_srgb,var(--danger)_12%,transparent)]'

/** The off state (`disabled` on the element itself). */
export const fieldDisabled =
    'disabled:cursor-not-allowed disabled:bg-field-off disabled:text-faint disabled:shadow-[inset_0_0_0_1px_var(--hairline)] dark:disabled:bg-field-off'

/** The off state for a wrapper holding a disabled control. */
export const fieldDisabledWithin =
    'has-disabled:cursor-not-allowed has-disabled:bg-field-off has-disabled:text-faint has-disabled:shadow-[inset_0_0_0_1px_var(--hairline)] dark:has-disabled:bg-field-off'

/** Ring and fill changes ease rather than snap. */
export const fieldTransition =
    'transition-[box-shadow,background-color,color] duration-150 ease-out motion-reduce:transition-none'

/**
 * Text inside a field: 14/20, tabular figures (fields hold IPs, sizes and IDs),
 * faint placeholder. 16px below `md`, and wherever fingers do the tapping, so
 * iOS does not zoom into the page when a field takes focus.
 */
export const fieldText =
    'text-base text-foreground tabular-nums placeholder:text-faint md:text-sm pointer-coarse:text-base'

/**
 * A yes-or-no choice drawn as a card (the boxed CheckboxForm, and a radio card
 * built from FieldLabel + Field): 16% ring on white at rest; once the control
 * inside is checked, a firmer 42% ring on the panel gray (Components board,
 * "Choices in a form").
 */
export const choiceCard =
    'rounded-control bg-card shadow-[0_0_0_1px_rgba(0,6,46,0.16)] transition-[box-shadow,background-color] duration-150 ease-out motion-reduce:transition-none dark:shadow-[0_0_0_1px_rgba(255,255,255,0.12)] has-data-checked:bg-panel has-data-checked:shadow-[0_0_0_1px_rgba(0,6,46,0.42)] dark:has-data-checked:bg-hover dark:has-data-checked:shadow-[0_0_0_1px_rgba(255,255,255,0.4)]'

/**
 * A row in a settings card: a switch row or a limit. Label (and an optional
 * hint) on the left at the card's 16px text inset, controls on the right, a
 * hairline above every row that follows another (Settings and Components
 * boards). Rows are flush with the card, so the card's content takes no
 * padding of its own (`<CardContent variant='flush'>`); inside padded content,
 * pass `className='px-0'`.
 */
export const settingRow =
    'flex min-h-13 w-full items-center justify-between gap-6 px-4 py-3 [[data-slot=setting-row]+&]:shadow-[inset_0_1px_0_var(--hairline)]'
