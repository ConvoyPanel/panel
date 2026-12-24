import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconPlus, IconX } from '@tabler/icons-react'
import { Controller, useFieldArray, useFormContext } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import { useShownField } from '@/components/ui/Form'
import { Input } from '@/components/ui/Input'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'

import { type FirewallPolicyForm, blankRule } from '../api.ts'

const actionStyles = {
    ACCEPT: 'text-success-text',
    DROP: 'text-danger-text',
    REJECT: 'text-danger-text',
} as const

/**
 * A policy's rules, in the order Proxmox checks them, each on one line:
 * direction, action, protocol, port, and the far end's address.
 */
const PolicyRulesField = () => {
    const { t } = useLingui()
    const { control, register, formState, watch } =
        useFormContext<FirewallPolicyForm>()
    const { fields, append, remove } = useFieldArray({ control, name: 'rules' })
    const rules = watch('rules')
    const error = formState.errors.rules

    useShownField('rules.*')

    const directions = [
        { value: 'in', label: t`Inbound` },
        { value: 'out', label: t`Outbound` },
    ]
    const actions = [
        { value: 'ACCEPT', label: 'ACCEPT' },
        { value: 'DROP', label: 'DROP' },
        { value: 'REJECT', label: 'REJECT' },
    ]

    return (
        <fieldset className='flex min-w-0 flex-col gap-2'>
            <legend className='text-hint text-foreground mb-1.5 font-medium'>
                {t`Rules`}
            </legend>
            <p className='text-muted-foreground text-xs'>
                {t`Rules are checked from the top, and the first match wins. Policies for tagged servers come first, then tagged nodes, then all servers. A customer’s own rules come last.`}
            </p>
            {fields.length > 0 && (
                <ol className='rounded-control shadow-[inset_0_0_0_1px_var(--edge)]'>
                    {fields.map((field, index) => {
                        const position = index + 1
                        const direction = rules[index]?.direction ?? 'out'
                        const action = rules[index]?.action ?? 'DROP'
                        const rowError = Array.isArray(error)
                            ? error[index]
                            : undefined

                        return (
                            <li
                                key={field.id}
                                className='flex flex-col gap-1 border-b px-2 py-2 last:border-b-0'
                            >
                                <div className='grid grid-cols-[6.5rem_6rem_minmax(0,1fr)_minmax(0,1.2fr)_minmax(0,1.4fr)_1.75rem] items-center gap-1.5 max-sm:grid-cols-2'>
                                    <Controller
                                        control={control}
                                        name={`rules.${index}.direction`}
                                        render={({ field }) => (
                                            <Select
                                                items={directions}
                                                modal={false}
                                                value={field.value}
                                                onValueChange={field.onChange}
                                            >
                                                <SelectTrigger
                                                    size='sm'
                                                    className='w-full'
                                                    aria-label={t`Direction of rule ${position}`}
                                                >
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {directions.map(item => (
                                                        <SelectItem
                                                            key={item.value}
                                                            value={item.value}
                                                        >
                                                            {item.label}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        )}
                                    />
                                    <Controller
                                        control={control}
                                        name={`rules.${index}.action`}
                                        render={({ field }) => (
                                            <Select
                                                items={actions}
                                                modal={false}
                                                value={field.value}
                                                onValueChange={field.onChange}
                                            >
                                                <SelectTrigger
                                                    size='sm'
                                                    aria-label={t`Action of rule ${position}`}
                                                    className={cn(
                                                        'w-full font-semibold tracking-wide',
                                                        actionStyles[action]
                                                    )}
                                                >
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {actions.map(item => (
                                                        <SelectItem
                                                            key={item.value}
                                                            value={item.value}
                                                        >
                                                            {item.label}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        )}
                                    />
                                    <Input
                                        {...register(`rules.${index}.protocol`)}
                                        className='h-7 px-2 text-xs'
                                        placeholder={t`any`}
                                        aria-label={t`Protocol of rule ${position}`}
                                        autoComplete='off'
                                    />
                                    <Input
                                        {...register(`rules.${index}.port`)}
                                        className='h-7 px-2 font-mono text-xs'
                                        placeholder={t`Ports`}
                                        aria-label={t`Ports of rule ${position}`}
                                        autoComplete='off'
                                    />
                                    <Input
                                        {...register(`rules.${index}.address`)}
                                        className='h-7 px-2 font-mono text-xs'
                                        placeholder={
                                            direction === 'in'
                                                ? t`Any source`
                                                : t`Any destination`
                                        }
                                        aria-label={
                                            direction === 'in'
                                                ? t`Source of rule ${position}`
                                                : t`Destination of rule ${position}`
                                        }
                                        autoComplete='off'
                                    />
                                    <Button
                                        type='button'
                                        variant='ghost'
                                        size='icon-sm'
                                        aria-label={t`Remove rule ${position}`}
                                        onClick={() => remove(index)}
                                    >
                                        <IconX className='size-4' />
                                    </Button>
                                </div>
                                {rowError && (
                                    <p className='text-destructive text-xs'>
                                        {Object.values(rowError)
                                            .map(issue =>
                                                typeof issue === 'object' &&
                                                issue !== null &&
                                                'message' in issue
                                                    ? String(issue.message)
                                                    : null
                                            )
                                            .filter(Boolean)
                                            .join(' ')}
                                    </p>
                                )}
                            </li>
                        )
                    })}
                </ol>
            )}
            {error && !Array.isArray(error) && error.message && (
                <p className='text-destructive text-xs'>{error.message}</p>
            )}
            <Button
                type='button'
                variant='outline'
                size='sm'
                className='self-start'
                onClick={() => append(blankRule())}
            >
                <IconPlus className='size-4' />
                {t`Add rule`}
            </Button>
        </fieldset>
    )
}

export default PolicyRulesField
