import { Trans } from '@lingui/react/macro'

/**
 * The first stop for Tab on every page, invisible until it is reached: past
 * the sidebar and the top bar, into the page itself.
 */
const SkipLink = () => (
    <a
        href='#content'
        // Focus moves here rather than by the address, so the page keeps its
        // own and Back doesn't have to undo it.
        onClick={event => {
            event.preventDefault()
            document.getElementById('content')?.focus()
        }}
        className={
            'glass rounded-control focus-visible:shadow-focus fixed top-2 left-2 z-50 px-3 py-2 text-sm font-medium not-focus:sr-only'
        }
    >
        <Trans>Skip to content</Trans>
    </a>
)

export default SkipLink
