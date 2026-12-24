import Can from '@/features/auth/components/Can.tsx'
import { Trans } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { ResponsiveDialog } from '@/components/ui/ResponsiveDialog'

import NewServerDialog from './NewServerDialog'

/**
 * New server on the servers lists: the button, for the toolbar and the empty
 * state, and the quick dialog it opens, to mount once beside them. In the empty
 * state the dialog would go when the first server arrives, and with it the
 * login details it shows.
 */
const useNewServer = () => {
    const [open, setOpen] = useState(false)

    return {
        newServerButton: (
            <Can permission='servers.manage'>
                <Button onClick={() => setOpen(true)}>
                    <IconPlus className={'size-4'} />
                    <Trans>New server</Trans>
                </Button>
            </Can>
        ),
        newServerDialog: (
            <ResponsiveDialog open={open} onOpenChange={setOpen}>
                <NewServerDialog onDone={() => setOpen(false)} />
            </ResponsiveDialog>
        ),
    }
}

export default useNewServer
