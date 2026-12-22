import { useHardwareSchema } from '@/features/images/hardware/api'
import { HardwareSchema, PveParameter } from '@/types/image.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus, IconX } from '@tabler/icons-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { useFormContext } from 'react-hook-form'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { FieldError } from '@/components/ui/Field'
import { Input } from '@/components/ui/Input'
import { Label } from '@/components/ui/Label'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'

/**
 * The fields worth putting in front of an admin, in the order they matter.
 *
 * Everything else Proxmox accepts is still reachable through the advanced rows
 * below — this is about what the form volunteers, not what it permits.
 */
const PROMOTED = ['bios', 'machine', 'scsihw', 'cpu', 'agent', 'vga', 'boot']

/**
 * Proxmox lists a numbered setting once, as `serial[n]`, and takes it as
 * `serial0`, `serial1` and so on.
 */
const definitionFor = (schema: HardwareSchema | undefined, key: string) =>
    schema?.parameters?.[key] ??
    schema?.parameters?.[key.replace(/\d+$/, '[n]')]

interface Props {
    /** Whose Proxmox to validate against. Null uses the panel's bundled copy. */
    nodeId?: number | null
    ostype: string
}

/**
 * Edits a hardware overlay without ever showing anyone JSON.
 *
 * Every control here is built from the schema Proxmox itself publishes: the
 * options in a select are that node's enum, the help text is Proxmox's own
 * description, and a parameter the running version does not accept never
 * appears. Nothing about Proxmox's rules is restated in this file, so nothing
 * here can drift out of step with them.
 *
 * A field left alone stays *unset* rather than being written with its default.
 * That is the whole contract of an overlay: an untouched field follows the OS
 * default, including when that default later changes.
 */
const HardwareForm = ({ nodeId, ostype }: Props) => {
    const form = useFormContext()
    const { data: schema, isLoading } = useHardwareSchema(nodeId)
    const [showAdvanced, setShowAdvanced] = useState(false)
    // Settings added here or emptied, which keep their row until Remove.
    // An empty value isn't stored, so `hardware` alone would drop the row.
    const [kept, setKept] = useState<string[]>([])
    const keep = (key: string) =>
        setKept(current =>
            current.includes(key) ? current : [...current, key]
        )
    const errorRef = useRef<HTMLDivElement>(null)

    const hardware: Record<string, unknown> = form.watch('hardware') ?? {}
    const defaults =
        schema?.defaults?.[ostype] ?? schema?.defaults?.['l26'] ?? {}
    // The server refuses the overlay as a whole, so its message goes under
    // the section rather than under one field.
    const error = form.formState.errors.hardware as
        | { message?: string }
        | undefined

    // Save is at the bottom of a long form, so the message could otherwise
    // land out of sight.
    useEffect(() => {
        if (error?.message)
            errorRef.current?.scrollIntoView({ block: 'nearest' })
    }, [error?.message])

    const set = (key: string, value: unknown) => {
        const next = { ...hardware }

        // Empty means "inherit", not "set to empty" — so the key is removed
        // rather than written as a blank, and the OS default applies again.
        if (value === '' || value === undefined || value === null) {
            delete next[key]
        } else {
            next[key] = value
        }

        form.setValue('hardware', next, { shouldDirty: true })
        form.clearErrors('hardware')
    }

    const promoted = useMemo(
        () =>
            PROMOTED.filter(key => schema?.parameters?.[key]).map(key => ({
                key,
                parameter: schema!.parameters[key],
            })),
        [schema]
    )

    const extra = [...new Set([...Object.keys(hardware), ...kept])].filter(
        key => !PROMOTED.includes(key) && !schema?.metaKeys?.includes(key)
    )

    if (isLoading) {
        return (
            <p className={'text-muted-foreground text-sm'}>
                <Trans>Loading Proxmox settings…</Trans>
            </p>
        )
    }

    return (
        <div className={'flex flex-col gap-4 [&>button]:self-start'}>
            {schema && schema.nodeId === null && (
                <Alert variant={'warning'}>
                    <AlertDescription>
                        <Trans>
                            No node responded, so these options come from
                            Convoy’s bundled copy of the Proxmox settings.
                        </Trans>
                    </AlertDescription>
                </Alert>
            )}

            {promoted.map(({ key, parameter }) => (
                <HardwareField
                    key={key}
                    name={key}
                    parameter={parameter}
                    value={hardware[key]}
                    inherited={defaults[key]}
                    onChange={value => set(key, value)}
                />
            ))}

            {extra.map(key => (
                <HardwareField
                    key={key}
                    name={key}
                    parameter={definitionFor(schema, key) ?? {}}
                    value={hardware[key]}
                    inherited={defaults[key]}
                    onChange={value => {
                        keep(key)
                        set(key, value)
                    }}
                    onRemove={() => {
                        setKept(current => current.filter(k => k !== key))
                        set(key, '')
                    }}
                />
            ))}

            <FieldError ref={errorRef} errors={[error]} />

            {showAdvanced ? (
                <AddSetting
                    schema={schema}
                    taken={[...PROMOTED, ...extra]}
                    onAdd={key => {
                        keep(key)
                        setShowAdvanced(false)
                    }}
                    onCancel={() => setShowAdvanced(false)}
                />
            ) : (
                <Button
                    type={'button'}
                    variant={'outline'}
                    size={'sm'}
                    onClick={() => setShowAdvanced(true)}
                >
                    <IconPlus className={'size-4'} /> <Trans>Add setting</Trans>
                </Button>
            )}
        </div>
    )
}

interface FieldProps {
    name: string
    parameter: PveParameter
    value: unknown
    inherited: unknown
    onChange: (value: unknown) => void
    /** A setting outside the promoted ones, which can be taken off again. */
    onRemove?: () => void
}

const HardwareField = ({
    name,
    parameter,
    value,
    inherited,
    onChange,
    onRemove,
}: FieldProps) => {
    const { t } = useLingui()
    const isSet = value !== undefined && value !== null && value !== ''
    const inheritedValue = String(inherited)
    const proxmoxDefault = String(parameter.default)
    const placeholder =
        inherited !== undefined
            ? t`${inheritedValue} (inherited)`
            : parameter.default !== undefined
              ? t`${proxmoxDefault} (Proxmox default)`
              : t`Not set`

    return (
        <div className={'space-y-1.5'}>
            <div className={'flex items-center justify-between gap-2'}>
                <Label>{name}</Label>
                {(isSet || onRemove) && (
                    <button
                        type={'button'}
                        className={
                            'text-hint text-muted-foreground hover:text-foreground underline-offset-4 hover:underline'
                        }
                        onClick={onRemove ?? (() => onChange(''))}
                    >
                        {onRemove ? t`Remove` : t`Reset`}
                    </button>
                )}
            </div>

            {parameter.enum ? (
                <Select
                    value={isSet ? String(value) : ''}
                    onValueChange={onChange}
                >
                    <SelectTrigger>
                        <SelectValue placeholder={placeholder} />
                    </SelectTrigger>
                    <SelectContent>
                        {parameter.enum.map(option => (
                            <SelectItem key={option} value={option}>
                                {option}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            ) : (
                <Input
                    value={isSet ? String(value) : ''}
                    placeholder={placeholder}
                    onChange={event => onChange(event.target.value)}
                />
            )}

            {parameter.description && (
                <p className={'text-hint text-muted-foreground'}>
                    {parameter.description}
                </p>
            )}
        </div>
    )
}

/**
 * Adds a parameter by picking it, never by typing a key.
 *
 * A misspelled key is the one failure a free-form editor makes easy and this
 * makes impossible: the list is exactly what Proxmox accepts.
 */
const AddSetting = ({
    schema,
    taken,
    onAdd,
    onCancel,
}: {
    schema?: HardwareSchema
    taken: string[]
    onAdd: (key: string) => void
    onCancel: () => void
}) => {
    const { t } = useLingui()
    // A numbered family is offered as its first free number.
    const nextFree = (family: string) => {
        const base = family.slice(0, -'[n]'.length)
        let index = 0
        while (taken.includes(`${base}${index}`)) index++

        return `${base}${index}`
    }

    const options = Object.keys(schema?.parameters ?? {})
        .map(key => (key.endsWith('[n]') ? nextFree(key) : key))
        .filter(key => !taken.includes(key))
        .sort()

    return (
        <div className={'flex items-end gap-2'}>
            <div className={'grow space-y-1.5'}>
                <Label>
                    <Trans>Proxmox setting</Trans>
                </Label>
                <Select
                    onValueChange={(value: string | null) =>
                        value && onAdd(value)
                    }
                >
                    <SelectTrigger>
                        <SelectValue placeholder={t`Choose a setting`} />
                    </SelectTrigger>
                    <SelectContent>
                        {options.map(key => (
                            <SelectItem key={key} value={key}>
                                {key}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>
            <Button
                type={'button'}
                variant={'ghost'}
                size={'icon'}
                onClick={onCancel}
                aria-label={t`Cancel`}
            >
                <IconX className={'size-4'} />
            </Button>
        </div>
    )
}

export default HardwareForm
