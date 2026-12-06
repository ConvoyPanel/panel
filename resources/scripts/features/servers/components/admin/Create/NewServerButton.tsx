import { buttonVariants } from '@/components/ui/Button'
import { IconPlus } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'

// Seam for the New server flow: the list renders this, and the flow owns
// what it opens.
const NewServerButton = () => (
    <Link className={buttonVariants()} to='/admin/servers/create'>
        <IconPlus className={'size-4'} />
        New server
    </Link>
)

export default NewServerButton
