# Card design

How cards, tables, status and empty states are built in the panel. Read this before
adding a card-shaped surface (a settings section, a dashboard tile, a list of records) so
it uses the same parts as everything else instead of re-deciding padding, headers and
footers.

The design comes from the redesign boards (`Cards`, `Components`, `Main`, `Servers`,
`Dashboard`, `Empty`, `Frost`) and the tokens in `resources/scripts/app.css`, mapped in
`tailwind.config.cjs`. The class values live in the primitives; take them from there,
not from this page.

## A card is a tray holding a card

Every card-shaped surface is two layers:

- **The tray** (`Card`): a recessed gray surface (`bg-tray`, radius 12, inset
  `shadow-tray`) with 4px padding and a 4px gap between its parts. It holds the title row,
  the column labels, the footer: the things that describe the content.
- **The card** (`CardContent`): the white surface inside it (`bg-card`, radius 8,
  `shadow-card`) holding the content itself: fields, rows, a chart, an empty state.

```tsx
<Card>
    <CardHeader>
        <CardTitle>Specifications</CardTitle>
        <CardAction>
            <Button variant='outline'>Edit</Button>
        </CardAction>
    </CardHeader>
    <CardContent variant='rows' as='dl'>
        <CardDetail label='Memory'>8 GiB</CardDetail>
        <CardDetail label='Disk'>80 GiB</CardDetail>
    </CardContent>
    <CardFooter>
        <span>Changed 2 days ago</span>
        <Button variant='outline'>Resize</Button>
    </CardFooter>
</Card>
```

| Part | File | What it is |
| --- | --- | --- |
| `Card` | `components/ui/Card/Card.tsx` | The tray. `flex-col`, 4px padding, 4px gap. |
| `CardHeader` | `.../CardHeader.tsx` | Title row: 8px 16px (4px less at the bottom, the gap makes it up). 36px tall. |
| `CardTitle` | `.../CardTitle.tsx` | 14/20, 500, ink. Renders `h2`; change with `as`. |
| `CardDescription` | `.../CardDescription.tsx` | 13/20 muted, under the title. Usually leave it out (see below). |
| `CardAction` | `.../CardAction.tsx` | Right side of the title row, centered on the title's line. Counts, a state, 28px buttons. |
| `CardContent` | `.../CardContent.tsx` | The white card. `variant`: `default` (16px padding), `flush` (no padding, the content pads itself), `rows` (hairline-divided rows). `flex-1`. |
| `CardRow` | `.../CardRow.tsx` | One row in a `rows` card: at least 44px, 16px side padding. |
| `CardDetail` | `.../CardRow.tsx` | A key/value row: key muted on the left, value ink on the right. Inside `<CardContent variant='rows' as='dl'>`. |
| `CardFooter` | `.../CardFooter.tsx` | Footer in the tray, under the card: 13px muted status text on the left, the action on the right. |
| `CardTable` | `components/ui/CardTable` | A list of records as the tray's content (labels in the tray, rows in the card). See below. |

### The rules

1. **A tray has a title row or a column-label row, never both.** A titled tray that holds
   a table passes `title` to `CardTable`, which puts the title where the first column's
   label would be and the other labels on the same line (the Dashboard board's Nodes
   card).
2. **No subtitle by default.** The title names the card; a sentence under it repeating
   the title in other words is filler (AGENTS.md: no subtitles). If the header has
   something real to add, a count or a state ("Mail not set up"), it goes in `CardAction`
   on the right. `CardDescription` is for the rare card whose title cannot say what it
   holds.
3. **Content goes in a `CardContent`, never straight in the `Card`.** Content directly in
   the tray renders on the gray with no white card under it. The exceptions are the
   parts built to sit in the tray: `CardHeader`, `CardFooter`, `CardTable`, and a
   `DataTable`'s own tray.
4. **No padding tricks.** Do not put `p-0`, `pt-0` or `p-5` on a card part to get a
   different shape. Pick the variant: `flush` when the content meets the card's edges and
   pads itself, `rows` for a list of rows. A `className` on a part is for layout inside it
   (`flex flex-col gap-4`), not for its padding.
5. **Rows are divided by hairlines, not gaps.** Use `variant='rows'`; it draws the line
   between rows. Key/value rows are 44px (`CardDetail`), table rows 48px. The line is an
   inset box-shadow on the row, not a border, so it adds no height: a row holding a 28px
   control is still 44px, with no negative margin on the control.
6. **Buttons in a tray are 28px.** The title row and the footer size any `Button` inside
   them to 28px with 13px labels, so a page-sized button cannot end up in a footer by a
   missing `size` prop. On the page, buttons are 34px.
7. **Footer spacing is fixed.** A footer button sits 8px below the card, 8px in from the
   card's right edge (never flush with it) and 8px above the tray's edge: padding
   8px 8px 4px 16px. A footer with only text is 8px 16px 4px 16px. A lone button goes to
   the right. After a status line, the next element takes the slack, so the actions stay
   on the right even when a phone wraps them onto their own line; put two or more
   actions in one element (`<div className='flex items-center gap-2'>`) so they wrap
   together.
8. **One card or several.** A tray can hold more than one `CardContent`; they stack with
   the tray's 4px gap. Use it for two blocks that belong to one title, not to fake a
   divider.
9. **A form wrapping the parts is fine.** `<form>` straight inside the `Card`, around a
   `CardContent` and its `CardFooter`, is `display: contents`, so the parts keep the
   tray's gap.

### Cards side by side share one height

A grid row stretches every tray to the tallest one. The tray is `flex-col` and
`CardContent` is `flex-1`, so the shorter tray's card takes the extra height instead of
leaving gray under it. Nothing to opt into: use `variant='rows'` and put the trays in a
grid.

In a `rows` card the rows split the spare height evenly, but each grows by half its own
height at most (a 44px row to 66px). What is left stays white under the last row. A
single row beside a tall card used to become 200px with its content floating in the
middle. `CardContent` measures the rows to do this (`useRowCap`), since a CSS cap on a
row's height would also squeeze a row whose content is taller than the cap. A stretched
`CardTable` does the same: its rows grow to 72px and the rest of the height is an empty
row under them.

Put two cards side by side only when they hold comparable amounts. Pairing a two-row card
with a ten-row card leaves most of the short one blank; stack them instead.

## Tables

### `CardTable`: a short list in a card

`components/ui/CardTable` is the list-of-records shape for a card on a page: a few
addresses, a node's servers, roles. It goes **straight inside `Card`**, not inside a
`CardContent`: it draws its own white card.

```tsx
const columns: CardTableColumn<Address>[] = [
    { key: 'address', header: 'Address', cell: a => <CopyValue … /> },
    { key: 'gateway', header: 'Gateway', className: 'text-muted-foreground', cell: a => a.gateway },
]

<Card>
    <CardTable
        title='Addresses'
        caption='IP addresses allocated to this server'
        rows={addresses}
        rowKey={a => a.id}
        columns={columns}
        empty={<SimpleEmptyState … />}
        footer={<><span>Gateway 203.0.113.1</span><span>5 of 7</span></>}
    />
</Card>
```

What it decides:

- **Labels are the tray's label row**: 13px muted on the gray, not a band inside the
  card. With `title`, the title takes the first column's label.
- **Rows are 48px**, divided by hairlines, values in ink. Secondary text sets
  `text-muted-foreground` on its column.
- **Columns hug their content; one takes the slack** (the last, or the one marked
  `fill`). A one-column table gets a spacer so it stays a column.
- **The label row appears only when it says something**: a title, or a labeled column
  with a neighbor.
- **It scrolls rather than overhangs.** Labels and rows scroll sideways together inside
  the tray; at 390px wide a four-column table scrolls, the page does not.
- **`maxHeight`** caps the rows (`max-h-72` is about five) and makes the labels sticky,
  as glass, for a card that sits beside something it must not push down.
- **`stretch`** lets the card fill a tray stretched beside a taller one. Rows grow to
  72px at most; the rest stays white under the last row.
- **`footer`** is text in the tray: shared facts on the left, a count on the right. An
  action goes in a `CardFooter` after the table.

A card shows a prefix of a list and links out (a 28px button in `CardAction`); the full
list belongs on the page whose subject it is.

### `DataTable`: a page-sized list

`components/ui/DataTable` is the same tray, built for a page: search and filters above
it, the table in the tray, paging in the tray's footer. It renders its own `Card`; do not
wrap it in one.

- **Toolbar** (`DataTableToolbar`, the same shape as `PageToolbar`): search at 34px on the
  left, then filters (`DataTableFacetedFilter`, a secondary button with a count), page
  actions on the right. Below `sm` the filters take a full-width row of their own, so
  the search and actions keep theirs; do not add a local `basis-full` for it.
- **Labels** in the tray, 13px muted. Sortable labels are plain text buttons with an
  arrow when sorted.
- **Rows** 48px in the white card, hairlines between them, hover `bg-panel`.
- **Row menu** (`components/ui/Table/Actions`): an icon-only 28px `⋯` with no outline,
  in the last column.
- **Paging** in the tray footer (`DataTablePagination`, or `PaginationFooter` for a
  hand-built list): "1 to 12 of 128" on the left, Previous and Next as 28px secondary
  buttons on the right.
- **Selection**: a glass bar (`glass` + `shadow-glass`) floats over the list with
  "N selected", the bulk actions and a close button.
- **Phones**: pass `mobileRow` to render each record as a row in the same white card
  under `@md`; without it the table scrolls sideways inside the tray.

## Status

Three shapes, for three kinds of fact (Components board, "Status"):

| Kind | Shape | Component | Examples |
| --- | --- | --- | --- |
| Live state | 7px dot and its label, no ring or halo | `StatusDot` (`components/ui/Status`) | Running, Stopped, Online, Unreachable, Unknown |
| Condition | Tinted pill, 22px, radius 6, 12px 500 | `Badge` with `info`, `success`, `warning`, `danger`, `neutral` | Installing, Suspended, Failed |
| Tag | Small outlined pill, 20px, radius 5, 12px regular | `Badge variant='outline'` or `Tag` | A node's tags, Guest, Built in |

```tsx
<StatusDot tone='success'>Running</StatusDot>
<StatusDot tone='danger' strong>Unreachable</StatusDot>
<Badge variant='info'>Installing</Badge>
<Badge variant='warning'>Suspended</Badge>
<Tag>ams</Tag>
```

- `StatusDot` tones: `success` (running, online), `neutral` (stopped), `warning`
  (starting, stopping), `danger` (unreachable), `info` (in progress), `unknown` (nothing
  heard). `strong` colors the label too, at 500: beside a resource's name, or for a
  state someone has to act on (Unreachable in a table). A healthy state in a table keeps
  the row's color.
- The label is always there. Color alone does not separate Stopped from Unknown for
  everyone, and those mean different things.
- `PowerStateBadge` (servers) and `NodeStatusIndicator` (nodes) are the dot.
- Conditions: a failure is `danger`, work in progress `info`, a suspension `warning`.
  `Badge`'s `default`/`secondary` is the neutral pill; `destructive` is `danger`.

## Notices

Something about the page that needs a look is a `NoticeLine` (`components/ui/Notice`): a
7px amber dot and one or two sentences in ink. No box, no title, no tinted bar.

```tsx
<PageToolbar actions={<Actions />}>
    <NoticeLine>Restart to apply the new password.</NoticeLine>
</PageToolbar>

<NoticeLine
    action={
        <Button variant='outline' size='sm'>
            Open node
        </Button>
    }
>
    This server's node can't be reached.
</NoticeLine>
```

- On a page with a `PageToolbar` it is a child of the toolbar, level with the buttons. On
  others it goes under the heading, in a dialog above the fields, in a card above its rows.
- When the page has the button that settles it, the notice has none of its own and that
  button gets a `NoticeDot` before its label.
- Several go in a `NoticeList`, which takes no space while it is empty.
- `Alert` is for what failed (`destructive`) and for a plain note about a form (`default`,
  `info`). It has no use for amber.

## Meters

`LinearProgressBar` is a 4px track (`bg-segment`, radius 2) with a fill. The fill is ink
unless you give it a color: a resource's series color (`bg-chart-cpu`, `-memory`,
`-disk`, `-bandwidth`), and `bg-danger` when it runs hot (`meterFill` in the admin
overview helpers switches a series fill to danger at 90%).

A new value retargets in 500ms ease-in-out, on the transform only. The figure beside it
changes at once: digits snap, they do not count up. Both respect
`prefers-reduced-motion`.

`UsageMeter` is one amount against its limit, across a whole card: the figure, what it is out
of and what is left on one line, the bar under them, and two small notes under the bar. Its
bar is gray, yellow from 80% and red at the limit, when the figure turns red as well. Without
a `percent` there is no bar, for something without a limit.

`SegmentedProgressBar` is the same track with several fills end to end; each segment
passes its color as a CSS value (`var(--chart-disk)`).

A meter needs a real ratio. When the data is missing, show a dash, not an empty bar: an
empty bar says "nothing in use", which is a different claim from "we don't know".

The dashboard's `Sparkline` takes a `color`: faint gray by default (the metric tiles are
counts), a series token when the line is one resource. Never `var(--primary)`, which is
ink.

## Empty states

`SimpleEmptyState` (`components/ui/EmptyStates`), inside a `CardContent` (or a
`CardTable`'s `empty`):

- an isometric line illustration above (`components/ui/Illustrations`: `stack` for
  something not there yet, `search` for a search or filter that matched nothing, `alert`
  for a list that failed to load; `none` for a small inline empty, which shows its icon
  in a 32px tile instead),
- the heading, which is the message, 15/22 500 ink: "No backups",
- one muted line with the next action: "Create a backup of this server.",
- the actions as 34px buttons.

```tsx
<Card>
    <CardContent>
        <SimpleEmptyState
            title='No backups'
            description='Create a backup of this server.'
            action={<Button>Create backup</Button>}
        />
    </CardContent>
</Card>
```

The art is only for empty states, never beside live data. `CollectionErrorState` is the
same shape with the `alert` scene and a Retry button.

A page that is one list goes in `ListPage` (`components/ui/ListPage`). The title stays
in its place, the empty state is centered under it, and the search and filters show only
when there is something to search. A page that is only a message (a server that can't be
opened) uses `SimpleEmptyState page`, with no title over it: its name is an `h1` for
screen readers, which shows on a phone, where there are no breadcrumbs.

`IsoArt` and `buildIsoScene` draw other scenes from rounded slabs if a page needs its
own; colors come from CSS variables on the `svg`, so dark mode follows the theme.

## While it loads

Gray shapes have the rows, columns and cards of what comes. `DataTable` and `CardTable`
draw them when their rows are `undefined`, so don't put a gray block in place of a table.
They remember on the device how many rows a list had and how wide its columns were
(`hooks/use-list-memory.ts`), and `ListPage` shows only the title for one that was empty.

## What moves

- A page changes with a 150ms fade, in place. A row grows into the page it opens, and
  Back shrinks it again, in 250ms (`lib/view-transitions.ts`). Only the page being left
  is a picture; the new one is live and takes clicks from its first frame.
- Rows glide when a list is sorted or a record comes or goes, in tables of up to 50 rows
  that show all of them. For a search, a filter, another page or a longer table they fade
  (`hooks/use-row-transition.ts`). Pass the table its `filter` when the page narrows the
  rows, so it can tell the two apart; `DataTable` does this by itself.
- The sidebar's highlight or the clicked row reacts at the click. A page that takes longer
  than 150ms gets a thin line along the top of the window (`Navigation/PageLine.tsx`).
- Nothing moves under `prefers-reduced-motion`, or while a dialog or menu is on screen.

## Forms in cards

- Group fields with `FieldGroup`, which owns the vertical rhythm: 16px between fields.
  Do not hand-space fields with `space-y-*`. Multi-column rows are
  `grid grid-cols-2 gap-3` inside the group.
- Mixing a field group with something else (an inline notice, a preview, a second group):
  `CardContent className='flex flex-col gap-4'`.
- A form that lives in one tray among other things on the page (Root password, DNS
  nameservers) keeps its primary action in that tray's `CardFooter`. Header-level
  actions go in `CardAction`.
- Yes or no inside a settings card is a switch row; inside a form or wizard where the user
  is choosing things it is a boxed checkbox card.
- A form that is the page (every settings page, even one with a single tray, Build &
  limits, the stepped create page) submits once, from the page: the `<form>` wraps the
  stack and ends with one 34px primary, right-aligned below the last tray, with Cancel
  or a secondary beside it where there is one (Settings board). The tray footers then
  hold only that tray's own status line and its own independent actions: Set up mail,
  Send test email, View report.
- Cap the form, not the page: the wrapper around the heading and the cards is
  `mx-auto w-full max-w-3xl` (or `max-w-4xl` for the create screens), so labels stay
  near their controls on a 1600px content area.
- Do not read a `@sm:`/`@md:` in a card as a statement about the card. The `@container`
  is usually `AppLayout`'s content area, so those queries measure the whole content
  width. Pick thresholds by measuring the rendered page.

### A form should ask only what is authored

The server create page used to put 24 controls on screen to collect the 8 answers that
are actually written per server. The rest are defaults or come from the preset. Two
devices fixed it, and both are worth using on any long form:

- **`FieldFold` (`components/ui/Forms`) states its values instead of asking for them.** A
  collapsed row reads `2 vCPU · 2 GiB · 20 GiB · unmetered · no backups` with an Edit
  beside it. Write the summary in the values, never as a field count. It opens itself
  when a field inside is dirty (applying a preset) or failed validation; every field in
  the group must be listed in `fields`, or its error is swallowed.
- **A unit belongs to the value, not the question.** `InputForm`'s `suffix` puts `MiB` or
  `GiB` inside the field, so `Memory` replaces `Memory (MiB)` plus a helper line.
  `FormControl` goes around `InputGroupInput`, not around `InputGroup`.

## Boolean form fields must never be handed `undefined`

`CheckboxForm`, `CheckboxItemForm` and `SwitchForm` all pass `field.value ?? false` to the
Base UI primitive. The `?? false` is load-bearing.

Base UI decides once, on the first render, whether a component is controlled
(`useControlled.mjs`: `React.useRef(controlled !== undefined)`). A form built with
`useForm({ resolver })` and no `defaultValues` yields `field.value === undefined` on that
render, so the primitive latches uncontrolled and ignores every value it gets afterwards,
including what a later `form.reset(...)` supplies. The box then renders Base UI's internal
state, and the first click reports `true`: a user who clicks once to turn something off
submits it on. It shipped once in node settings, where `verify_tls` could not be turned
off. The warning is development-only, so it is silent in production.

Give `useForm` real `defaultValues` as well, but the `?? false` in the primitives is what
makes every consumer safe.

## A clipped panel needs room for the focus ring

`CollapsiblePanel` and `AccordionContent` animate their height, which needs
`overflow: hidden`, and that crops the focus ring of a control against the panel's edge.
Both primitives carry `clip-slack` (`app.css`), which pads the clip box by `0.25rem` and
cancels the same amount in margin. Anything else that clips a box holding focusable
controls should use it too, rather than a local `px-1`.

`AlertDialogAction`/`AlertDialogCancel` used to paint `buttonVariants()` on themselves;
with `asChild` the parent's className merged last and overrode the `Button`'s variant. A
wrapper that is not the button must not style like one.

## Dialog family, Tabs and Select

A few deliberate choices that are easy to mistake for drift:

- `DialogContent`'s grid is `grid-cols-[minmax(0,1fr)]`. Without the `minmax(0, …)`
  floor, one long unbreakable value (a pasted SSH key) sizes the column past the popup's
  max width and the content renders outside it.
- Dialog enter and exit use Base UI's `data-starting-style` / `data-ending-style`
  transitions; nested dialogs scale and move their parent, which a transform keyframe
  would fight.
- `ResponsiveDialog` resolves the `md` breakpoint synchronously and once at its root
  (`getInitialValueInEffect: false`); otherwise a desktop Dialog mounts as a Drawer for a
  frame and remounts. Use `ResponsiveDialogBody` and `ResponsiveDialogFooter` rather than
  branching classes at the call site.
- Cancel and Close in a dialog footer are `ghost`; the confirming action carries the
  weight. `ConfirmDialog` (`useConfirmationStore().confirm`) does this by default, so do
  not pass `cancelButton: { variant: 'ghost' }`.
- On a phone `ResponsiveDialog` is a Drawer capped at the viewport height less 6rem.
  The header and footer stay put and `ResponsiveDialogBody` scrolls; a form around the
  body and footer is made a flex column so this holds through it. Do not add a local
  `max-h-*`/`overflow-y-auto` to the body.
- `TabsList` keeps `activateOnFocus` off: arrow keys move focus, Enter or Space
  activates, so moving past a tab cannot trigger its side effects (the passkey tab starts
  a WebAuthn ceremony).
- `SelectContent` keeps `alignItemWithTrigger`; pass `false` only when the popup must
  behave as a menu below the trigger.

## Closing a form with something typed in it

A click outside, Escape, a swipe or Back asks "Discard your changes?" when something was
entered. Cancel and the X close at once. Either way the form is clean the next time it opens.

- `Form` does this by itself for the dialog, drawer or sheet around it, from react-hook-form's
  `isDirty`. Once the dialog has closed, it resets the form to its default values, so there is
  nothing to reset by hand. A dialog that edits a record gives the form its values when it
  opens.
- A dialog that holds something else, such as a file being uploaded or a text field without a
  form, puts `<DiscardGuard isDirty={…} reset={…} />` (`components/ui/Dialog/dismissal.ts`)
  inside its content. Several in one dialog are fine.
- A field set in code only counts with `setValue(…, { shouldDirty: true })`.
- `AuthDialog` uses `FormProvider`: a typed password is nothing to lose.
- The question is stacked on the dialog. What it covers of the form is cleared first
  (`.dialog-popup::before` in `app.css`), so the two sets of buttons are never both on screen
  and its edge cuts through no text. On a sheet it has a scrim of its own.

## Touch screens

- Whatever can be tapped takes taps in 44px, and most of it is drawn smaller. One rule in
  `app.css` widens every link and button with an invisible `::after` under
  `pointer: coarse`. Buttons side by side share the space between them. A control with an
  `::after` of its own sets its own area; a link whose `::after` covers a card has to be
  `static`.
- Rows that touch each other can't be widened, so they are drawn 44px there: menu, picker and
  sidebar rows, and the buttons under a drawer.
- A drawer has no close button of its own while there are buttons at the bottom, and an X in
  the corner when there are none.
- A drawer follows the finger from anywhere in it. A mouse drags it by the strip at the top
  only, or nothing in it could be clicked but buttons and fields. What is itself dragged
  inside a drawer, such as a slider, needs `data-base-ui-swipe-ignore`, or the drawer moves
  with it.
- A row of buttons that scrolls sideways needs `overflow-y-hidden`, or it scrolls up and down
  by a pixel too.
- Anything pinned to an edge of the window stays clear of the phone's own bar and camera with
  `--safe-top`, `--safe-right`, `--safe-bottom` and `--safe-left`, which are 0 everywhere
  else: `bottom-[max(1rem,var(--safe-bottom))]`.

## Dialogs: centered or from the trigger

A dialog either opens where it rests, in the middle of the screen, or grows out of the
button that opened it (the Motion board's "Dialog from its trigger").

- **Centered.** It fades in and scales up from 96% in place. This is the default for
  `DialogContent`, `AlertDialogContent` and `ConfirmDialog`, and it is right for forms
  and anything with fields, the identity and password check, type-the-name confirmations
  (`RebuildConfirmDialog`, `DeleteServerDialog`), confirmations with `customActions`, and
  anything opened from a ⋯ menu item or a popover (the trigger goes away when the menu
  closes), from inside another dialog, or with no press at all. The command bar opens in
  place too. No dialog flies in from the control that opened it.
- **From the trigger.** The button itself grows into the dialog card and shrinks back
  into it on close. There are two of these:
    - a quick yes or no from a visible button that stays on the page: `TriggerConfirm`,
      picked by `confirm()` (below);
    - a short chooser or panel opened from a visible button whose purpose it continues:
      `DialogContent placement='trigger'`. The console picker grows out of Open console.
      Forms stay centered, even when a button opens them.

### Choosers and panels: `placement='trigger'`

`DialogContent placement='trigger'` (and `ResponsiveDialogContent placement='trigger'`,
which passes it on at desktop widths only) grows the dialog out of the button pressed to
open it. It is still a Base UI dialog: the focus trap, Escape, outside presses, the
backdrop and nested dialogs behave as in a centered one, and focus goes back to the
button when it closes.

- It takes the trigger only when the dialog opens within a second of a press on a button
  or link that is still on screen and not inside a menu, listbox, popover or open dialog.
  Otherwise it opens centered, so the same dialog opened from a ⋯ menu entry ("Console
  options…") or a shortcut needs nothing extra.
- Phones keep the drawer. `ResponsiveDialogContent` drops `placement` below `md`.
- The card is 400px wide (the centered dialog is 520px): a chooser stays close to the
  button it came from. It has the solid surface's padding and rows, and the caller's
  `className` applies to the content inside the card. Only the solid surface grows; the
  glass command bar ignores `placement='trigger'`.
- The scrim is the faint one `TriggerConfirm` uses (`bg-black/6`, `bg-black/30` in dark
  mode) rather than the centered dialog's gray wash, on the morph's 340ms and 220ms.
- If the content changes height after it opens (a notice that loads), the card follows
  it, keeping the edge it grew from. On a window resize it moves with the button.

Other dialogs that fit the rule but have not been moved: the account security panels
opened from their row buttons (Passkeys "Manage" in `PasskeysMainDialog`, Recovery codes
"View" in `RecoveryCodesMainDialog`, Authenticator app "Manage" in
`AuthenticatorMainDialog`). Ones that do not: the create and edit forms; `WebhookSecret`,
which opens with no press after a webhook is saved; `TestConnectionButton`'s result,
which arrives after the test rather than on the press; and the wide
`TelemetryReportDialog`.

### Confirmations: `TriggerConfirm` or `ConfirmDialog`

`useConfirmationStore().confirm()` picks between the trigger card and the centered
dialog on its own. The trigger card (`TriggerConfirm`) grows into a 256px card, centered
on the button and 14px higher, holding the title, at most one short line, and Cancel
beside the confirming action: a gray button, with a red label when the action is
destructive. The two take half of the card each; a label that needs more room goes on
a line of its own, above Cancel. The scrim, Escape, scrolling the button away and
resizing the window answer "no" as Cancel does, and the card shrinks back into the
button.

`confirm()` takes the trigger card on the same press rule as `placement='trigger'`
above, and only when the call has no `customActions`. Otherwise it takes the centered
dialog. Per call, `placement: 'center'` forces the dialog and `placement: 'trigger'`
forces the card when the last pressed control is on screen.

The card has 224px for text. A description longer than about three lines there should
be tightened first; if it really needs the room, pass `placement: 'center'`. A refusal
with a disabled confirming button (a user who still owns servers) passes
`placement: 'center'` too, so it gets the dialog's Close.

- It is a `role='alertdialog'` labeled by its title and described by its line. Focus
  goes to the card itself, not the confirming button, so Enter can't confirm by
  accident; Tab reaches Cancel, then the button, and goes round the two.
- Callers `await confirm()` and then start their work, so on confirm the card shrinks
  back into the button, which then shows its own pending label (Restart, then
  Restarting).

### How the card moves

Both use one engine, `useTriggerMorph` in `components/ui/Dialog/trigger-morph.ts`; the
press rule is `pressedTrigger` in `components/ui/Dialog/pressed-trigger.ts`.

- The card is `position: fixed` and starts as the button's exact box: its rect,
  `border-radius`, `box-shadow` and background, read with `getComputedStyle` when it
  opens. The background is the button's color laid over whatever its ancestors paint,
  so a hovered, translucent button (`bg-primary/88`) starts opaque and the page does not
  show through the card mid-way. It ends as `bg-popover`, `rounded-dialog` and
  `shadow-dialog`. Size, position, radius, shadow and color move together: 340ms to
  open and 220ms to close, on `ease-drawer`. The console picker starts ink and turns
  white (dark in dark mode) on the way.
- The button's label is an inert, `aria-hidden` copy of the button. It fades out with a
  3px blur in 90ms; the content fades in over 220ms after 70ms. Closing reverses this
  (90ms out, then the label back in 160ms after 80ms). The real button is hidden with
  `visibility: hidden` until the close finishes, then shown and focused again.
- The content is laid out at its final width the whole time, so nothing reflows while
  the box grows. The card is centered on the button with its top 14px above the button's,
  stays 8px inside the viewport, and grows upwards when there is no room below, with its
  bottom edge 14px below the button's.
- The content takes clicks only once the card has finished growing: a card that grows
  upwards puts its content where the trigger was, and the second click of a double click
  must not act on it.
- Under `prefers-reduced-motion` it does not grow: it fades in and out in place, over
  the button, which stays visible.

## Auth screens

The auth screens use the same tray as every other card, at `sm:w-96`, under the Convoy
wordmark: the card holds two fields and a button, and more width is dead space. The
title ("Sign in") is the tray's title row, as an `h1`. The submit is a full-width 34px
button at the bottom of the white card, since it is the page's one primary; the tray
footer holds only the ghost passkey button. Providers sit above the fields, so an
account that signs in through one does not read past a form it can never submit. Two
earlier attempts at a
separate auth style (an underline-only input, a mono label and display title) were removed
because the screens stopped reading as the same app; do not reintroduce them.
