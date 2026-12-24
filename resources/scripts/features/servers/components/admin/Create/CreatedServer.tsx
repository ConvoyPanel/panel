import { imageLoginAccount } from '@/features/images/login-account.ts'
import type { Server } from '@/types/server.ts'
import { Trans } from '@lingui/react/macro'
import { IconArrowRight } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'

import { Button, buttonVariants } from '@/components/ui/Button'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import {
    ResponsiveDialogBody,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'

import LoginDetails, { type ServerLogin } from '../LoginDetails'
import { type ServerFormValues, cachedImage } from './form'

export interface CreatedServerInfo {
    id: number
    name: string
    /** Null when the owner chooses the operating system. */
    login: ServerLogin | null
}

/** What the dialog says about a server, from the form it was made with. */
export const createdServer = (
    server: Pick<Server, 'id' | 'name' | 'address'>,
    form: ServerFormValues
): CreatedServerInfo => {
    const image = cachedImage(form.imageGroupId, form.imageUuid)

    return {
        id: server.id,
        name: server.name,
        login: form.deferredOsSelection
            ? null
            : {
                  address: server.address,
                  user: image ? imageLoginAccount(image) : null,
                  password: form.accountPassword ?? null,
              },
    }
}

interface Props {
    server: CreatedServerInfo
    onDone: () => void
    onAnother: () => void
}

/**
 * What a new server is reached with, in the dialog that made it. The panel
 * doesn't keep the password in a readable form, so a press outside the dialog
 * doesn't close it.
 */
const CreatedServer = ({
    server: { id, name, login },
    onDone,
    onAnother,
}: Props) => {
    useHoldDialogDismiss(!!login?.password)

    return (
        <>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>
                    {login ? (
                        <Trans>{name} is installing</Trans>
                    ) : (
                        <Trans>{name} is created</Trans>
                    )}
                </ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    {!login ? (
                        <Trans>The owner chooses the operating system.</Trans>
                    ) : login.password ? (
                        <Trans>The password isn’t shown again.</Trans>
                    ) : (
                        <Trans>You sign in with the SSH key.</Trans>
                    )}
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>
            {login && (
                <ResponsiveDialogBody>
                    <LoginDetails {...login} />
                </ResponsiveDialogBody>
            )}
            <ResponsiveDialogFooter
                secondary={
                    <Link
                        to={'/admin/servers/$serverId'}
                        params={{ serverId: String(id) }}
                        ignoreBlocker
                        className={buttonVariants({
                            variant: 'ghost',
                            // Text in line with the card; the drawer centers it.
                            className:
                                'in-data-[slot=dialog-footer]:-ml-2 in-data-[slot=dialog-footer]:px-2',
                        })}
                    >
                        <Trans>Open server</Trans>
                        <IconArrowRight className={'size-[15px]'} />
                    </Link>
                }
            >
                <Button type={'button'} variant={'outline'} onClick={onAnother}>
                    <Trans>Create another</Trans>
                </Button>
                <Button type={'button'} onClick={onDone}>
                    <Trans>Done</Trans>
                </Button>
            </ResponsiveDialogFooter>
        </>
    )
}

export default CreatedServer
