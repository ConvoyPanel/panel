import { usePasskeysModalStore } from '@/features/account/components/PasskeysContainer.tsx'
import { Passkey as PasskeyType } from '@/features/account/types.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import { IconKey } from '@tabler/icons-react'
import { format } from 'date-fns'

import { CardRow } from '@/components/ui/Card'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import Actions from '@/components/ui/Table/Actions.tsx'

interface Props {
    passkey: PasskeyType
}

/** A key's mark: a key glyph on a neutral tile, like a node's in its list. */
export const KeyGlyph = () => (
    <span
        aria-hidden
        className={
            'bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px]'
        }
    >
        <IconKey className={'size-4'} stroke={1.75} />
    </span>
)

const Passkey = ({ passkey }: Props) => {
    const openModal = useOpenModal(usePasskeysModalStore)

    return (
        <CardRow role={'listitem'}>
            <span className={'flex min-w-0 items-center gap-3'}>
                <KeyGlyph />
                <span className={'flex min-w-0 flex-col'}>
                    <span className={'text-foreground truncate font-medium'}>
                        {passkey.name}
                    </span>
                    <span
                        className={
                            'text-hint text-muted-foreground tabular-nums'
                        }
                    >
                        Added {format(passkey.createdAt, 'MMM d, yyyy')}
                    </span>
                </span>
            </span>
            <Actions>
                <DropdownMenuItem onClick={() => openModal('rename', passkey)}>
                    Rename
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    variant={'destructive'}
                    onClick={() => openModal('delete', passkey)}
                >
                    Delete
                </DropdownMenuItem>
            </Actions>
        </CardRow>
    )
}

export default Passkey
