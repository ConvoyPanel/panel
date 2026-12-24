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
    id: number
    name: string
    /** What it has free, beside the name where there is room. */
    free: string | null
    /** Under the name in the list. */
    detail: string | null
    isRefused: boolean
}

interface PlaceSelectProps {
    label: string
    placeholder: string
    options: Option[]
    value: number | null
    onChange: (id: number) => void
}

const PlaceSelect = ({
    label,
    placeholder,
    options,
    value,
    onChange,
}: PlaceSelectProps) => (
    <Field>
        <FieldLabel>{label}</FieldLabel>
        <Select
            value={value}
            onValueChange={id => onChange(Number(id))}
            items={options.map(({ id, name }) => ({ value: id, label: name }))}
        >
            <SelectTrigger className={'w-full'}>
                <SelectValue placeholder={placeholder}>
                    {(id: unknown) => {
                        const option = options.find(row => row.id === id)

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
                        key={option.id}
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
    onStorage: (id: number) => void
    /** Empty for a server without a network. */
    networks: MigrationNetwork[]
    networkId: number | null
    onNetwork: (id: number) => void
}

/** Where the disks and the network card go on the picked node. */
const MoveFields = ({
    storages,
    storageId,
    onStorage,
    networks,
    networkId,
    onNetwork,
}: Props) => {
    const { t } = useLingui()

    const storageOptions = storages.map(({ id, name, freeBytes, refusal }) => {
        const size = freeBytes === null ? null : formatBytes(freeBytes, 0)
        const free = size && t`${size} free`

        return { id, name, free, detail: refusal ?? free, isRefused: !!refusal }
    })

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
            detail:
                refusal ??
                (keepsAddresses
                    ? t`Keeps its addresses`
                    : [t`Gets new addresses`, free]
                          .filter(Boolean)
                          .join(' · ')),
            isRefused: !!refusal,
        }
    })

    if (storages.length === 0 && networks.length === 0) return null

    return (
        <div className={'grid grid-cols-2 gap-3'}>
            {storages.length > 0 && (
                <PlaceSelect
                    label={t`Storage`}
                    placeholder={t`Choose a storage`}
                    options={storageOptions}
                    value={storageId}
                    onChange={onStorage}
                />
            )}
            {networks.length > 0 && (
                <PlaceSelect
                    label={t`Network`}
                    placeholder={t`Choose a network`}
                    options={networkOptions}
                    value={networkId}
                    onChange={onNetwork}
                />
            )}
        </div>
    )
}

export default MoveFields
