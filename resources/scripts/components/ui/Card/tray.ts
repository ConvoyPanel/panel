/**
 * Buttons inside a tray (its title row and its footer) are 28px with 13px
 * labels; on the page they are 34px. The tray decides, so a call site cannot
 * put a page-sized button in a tray footer by forgetting a size prop.
 *
 * An icon-only button (`size='icon'` or `'icon-sm'`, which carry `p-0`) stays
 * square at 28px. It is told apart by that class rather than by its content:
 * a selector cannot see text nodes, so "only an svg inside" also matches a
 * labelled button with a trailing chevron.
 */
export const trayControls = [
    '[&_[data-slot=button]]:h-7',
    '[&_[data-slot=button]]:text-hint',
    '[&_[data-slot=button]:not([class~=p-0])]:px-3',
    '[&_[data-slot=button][class~=p-0]]:w-7',
].join(' ')
