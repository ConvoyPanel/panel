import { SimpleEmptyState } from '@/components/ui/EmptyStates'

/**
 * What a suspended server shows in place of every page: the whole content
 * area is the state (Empty board), since nothing on the server can be used.
 */
const SuspendedServer = () => (
    <SimpleEmptyState
        page
        illustration={'alert'}
        title={'This server is suspended'}
        description={'Contact your provider to get access back.'}
    />
)

export default SuspendedServer
