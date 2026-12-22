import { Trans } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'

import NewServerDialog from './NewServerDialog'

/**
 * New server on the servers list and its empty state. It opens the quick
 * dialog; the dialog's More options leads on to the stepped page.
 */
const NewServerButton = () => {
    const [open, setOpen] = useState(false)

    return (
        <ResponsiveDialog open={open} onOpenChange={setOpen}>
            <ResponsiveDialogTrigger
                render={
                    <Button>
                        <IconPlus className={'size-4'} />
                        <Trans>New server</Trans>
                    </Button>
                }
            />
            <NewServerDialog onDone={() => setOpen(false)} />
        </ResponsiveDialog>
    )
}

export default NewServerButton
