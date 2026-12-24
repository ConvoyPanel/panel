import type {
    MigrationNetwork,
    MigrationStorage,
} from '@/features/servers/admin/migration.ts'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { formatNumber } from '@/utils/format.ts'
import { plural } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'

import { Field, FieldLabel } from '@/components/ui/Field'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'

interface Option {
    /** Null for "Same as now". */
    id: number | null
    name: string
    /** What it has free, beside the name where there is room. */
    free: string | null
    /** Under the name in the list. */
    detail: string | null
    isRefused: boolean
}

interface PlaceSelectProps {
    id: string
    label: string
    placeholder: string
    options: Option[]
    value: number | null
    onChange: (id: number | null) => void
}

const PlaceSelect = ({
    id,
    label,
    placeholder,
    options,
    value,
    onChange,
}: PlaceSelectProps) => (
    <Field>
        <FieldLabel htmlFor={id}>{label}</FieldLabel>
        <Select
            value={value}
            onValueChange={next => onChange(next as number | null)}
            items={options.map(option => ({
                value: option.id,
                label: option.name,
            }))}
        >
            <SelectTrigger id={id} className={'w-full'}>
                <SelectValue placeholder={placeholder}>
                    {(picked: unknown) => {
                        const option = options.find(row => row.id === picked)

                        return option ? (
                            <>
                                <span className={'truncate'}>
                                    {option.name}
                                </span>
                                <span
                                    className={
                                        'text-muted-foreground text-[13px] max-sm:hidden'
                                    }
                                >
                                    {option.free}
                                </span>
                            </>
                        ) : (
                            placeholder
                        )
                    }}
                </SelectValue>
            </SelectTrigger>
            <SelectContent>
                {options.map(option => (
                    <SelectItem
                        key={option.id ?? 'same'}
                        value={option.id}
                        disabled={option.isRefused}
                    >
                        <span className={'flex min-w-0 flex-col'}>
                            <span>{option.name}</span>
                            {option.detail && (
                                <span
                                    className={
                                        'text-muted-foreground max-w-72 text-[13px] leading-[18px] whitespace-normal'
                                    }
                                >
                                    {option.detail}
                                </span>
                            )}
                        </span>
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    </Field>
)

interface Props {
    /** Empty when the disks stay where they are. */
    storages: MigrationStorage[]
    storageId: number | null
    onStorage: (id: number | null) => void
    /** Empty for a server without a network. */
    networks: MigrationNetwork[]
    networkId: number | null
    onNetwork: (id: number | null) => void
    /**
     * For several servers, which don't all have to go to one: each can also go
     * to what has the name of its own.
     */
    isForSeveral?: boolean
}

/** Where the disks and the network card go on the picked node. */
const MoveFields = ({
    storages,
    storageId,
    onStorage,
    networks,
    networkId,
    onNetwork,
    isForSeveral = false,
}: Props) => {
    const { t } = useLingui()
    const same: Option[] = isForSeveral
        ? [
              {
                  id: null,
                  name: t`Same as now`,
                  free: null,
                  detail: null,
                  isRefused: false,
              },
          ]
        : []

    const storageOptions = storages.map(({ id, name, freeBytes, refusal }) => {
        const size = freeBytes === null ? null : formatBytes(freeBytes, 0)
        const free = size && t`${size} free`

        return { id, name, free, detail: refusal ?? free, isRefused: !!refusal }
    })

    // What a network does to the addresses depends on the server.
    const effect = (keepsAddresses: boolean, free: string | null) => {
        if (isForSeveral) return free

        return keepsAddresses
            ? t`Keeps its addresses`
            : [t`Gets new addresses`, free].filter(Boolean).join(' · ')
    }

    const networkOptions = networks.map(network => {
        const { id, name, keepsAddresses, freeAddresses, refusal } = network
        const count =
            freeAddresses === null ? null : formatNumber(freeAddresses)
        const free =
            freeAddresses === null
                ? null
                : plural(freeAddresses, {
                      one: `${count} free IP`,
                      other: `${count} free IPs`,
                  })

        return {
            id,
            name,
            free: keepsAddresses ? null : free,
            detail: refusal ?? effect(keepsAddresses, free),
            isRefused: !!refusal,
        }
    })

    if (storages.length === 0 && networks.length === 0) return null

    return (
        <div className={'grid grid-cols-2 gap-3'}>
            {storages.length > 0 && (
                <PlaceSelect
                    id={'migration-storage'}
                    label={t`Storage`}
                    placeholder={t`Choose a storage`}
                    options={[...same, ...storageOptions]}
                    value={storageId}
                    onChange={onStorage}
                />
            )}
            {networks.length > 0 && (
                <PlaceSelect
                    id={'migration-network'}
                    label={t`Network`}
                    placeholder={t`Choose a network`}
                    options={[...same, ...networkOptions]}
                    value={networkId}
                    onChange={onNetwork}
                />
            )}
        </div>
    )
}

export default MoveFields
