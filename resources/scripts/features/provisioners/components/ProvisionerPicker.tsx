import { useProvisioners } from '@/features/provisioners/api.ts'
import { isolate } from '@/utils/bidi.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import {
    IconArrowDown,
    IconArrowUp,
    IconPlus,
    IconX,
} from '@tabler/icons-react'
import { useState } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'

interface Props {
    name: string
    disabled?: boolean
    /**
     * Why this image can't run provisioners. The field stays on the form,
     * disabled, with this as its explanation, rather than vanishing.
     */
    unavailableReason?: string
}

/**
 * Which provisioners an image runs, in order. At most ten, so a list with
 * up and down buttons does what dragging would, without the drag.
 */
const ProvisionerPicker = ({ name, disabled, unavailableReason }: Props) => {
    const { setValue } = useFormContext()
    const selected: string[] = useWatch({ name }) ?? []
    const { data: provisioners = [] } = useProvisioners()
    const [adding, setAdding] = useState<string | null>(null)

    const unavailable = Boolean(unavailableReason)
    const locked = disabled || unavailable

    const byUuid = new Map(provisioners.map(p => [p.uuid, p]))
    const available = provisioners.filter(p => !selected.includes(p.uuid))

    const set = (next: string[]) =>
        setValue(name, next, { shouldDirty: true, shouldValidate: true })

    const move = (index: number, by: -1 | 1) => {
        const next = [...selected]
        const [item] = next.splice(index, 1)
        next.splice(index + by, 0, item)
        set(next)
    }

    return (
        <FormField
            name={name}
            render={() => (
                <FormItem>
                    <FormLabel>
                        <Trans>Provisioners</Trans>
                    </FormLabel>
                    {!unavailable && selected.length > 0 && (
                        <ol
                            className={
                                'rounded-control divide-hairline divide-y border'
                            }
                        >
                            {selected.map((uuid, index) => {
                                const provisioner = byUuid.get(uuid)
                                const label =
                                    provisioner && isolate(provisioner.name)

                                return (
                                    <li
                                        key={uuid}
                                        className={
                                            'flex h-11 items-center gap-1 pr-1 pl-3'
                                        }
                                    >
                                        <span
                                            className={
                                                'text-muted-foreground w-5 shrink-0 tabular-nums'
                                            }
                                        >
                                            {index + 1}
                                        </span>
                                        <span
                                            className={
                                                'text-foreground min-w-0 grow truncate'
                                            }
                                        >
                                            {provisioner?.name ?? uuid}
                                        </span>
                                        <Button
                                            type={'button'}
                                            variant={'ghost'}
                                            size={'icon'}
                                            disabled={disabled || index === 0}
                                            onClick={() => move(index, -1)}
                                            aria-label={
                                                label
                                                    ? t`Run ${label} earlier`
                                                    : t`Run this earlier`
                                            }
                                        >
                                            <IconArrowUp className={'size-4'} />
                                        </Button>
                                        <Button
                                            type={'button'}
                                            variant={'ghost'}
                                            size={'icon'}
                                            disabled={
                                                disabled ||
                                                index === selected.length - 1
                                            }
                                            onClick={() => move(index, 1)}
                                            aria-label={
                                                label
                                                    ? t`Run ${label} later`
                                                    : t`Run this later`
                                            }
                                        >
                                            <IconArrowDown
                                                className={'size-4'}
                                            />
                                        </Button>
                                        <Button
                                            type={'button'}
                                            variant={'ghost'}
                                            size={'icon'}
                                            disabled={disabled}
                                            onClick={() =>
                                                set(
                                                    selected.filter(
                                                        value => value !== uuid
                                                    )
                                                )
                                            }
                                            aria-label={
                                                label
                                                    ? t`Remove ${label}`
                                                    : t`Remove provisioner`
                                            }
                                        >
                                            <IconX className={'size-4'} />
                                        </Button>
                                    </li>
                                )
                            })}
                        </ol>
                    )}
                    {(unavailable ||
                        (available.length > 0 && selected.length < 10)) && (
                        <div className={'flex gap-2'}>
                            <Select
                                items={available.map(p => ({
                                    value: p.uuid,
                                    label: p.name,
                                }))}
                                modal={false}
                                value={adding}
                                onValueChange={value =>
                                    setAdding(value as string | null)
                                }
                                disabled={locked}
                            >
                                <SelectTrigger className={'w-full'}>
                                    <SelectValue
                                        placeholder={t`Choose a provisioner`}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {available.map(p => (
                                        <SelectItem key={p.uuid} value={p.uuid}>
                                            {p.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Button
                                type={'button'}
                                variant={'outline'}
                                disabled={locked || !adding}
                                onClick={() => {
                                    if (!adding) return
                                    set([...selected, adding])
                                    setAdding(null)
                                }}
                            >
                                <IconPlus className={'size-4'} />{' '}
                                <Trans>Add</Trans>
                            </Button>
                        </div>
                    )}
                    {unavailable && (
                        <FormDescription>
                            {unavailableReason}{' '}
                            {selected.length > 0 &&
                                plural(
                                    { count: selected.length },
                                    {
                                        one: 'Saving removes the one attached.',
                                        other: 'Saving removes the # attached.',
                                    }
                                )}
                        </FormDescription>
                    )}
                    {!unavailable && provisioners.length === 0 && (
                        <FormDescription>
                            <Trans>None. Add one under Provisioners.</Trans>
                        </FormDescription>
                    )}
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default ProvisionerPicker
