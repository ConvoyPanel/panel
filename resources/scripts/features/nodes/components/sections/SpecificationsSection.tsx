import { Trans, useLingui } from '@lingui/react/macro'
import { IconCpu, IconDeviceSdCard } from '@tabler/icons-react'
import byteSize from 'byte-size'
import { useState } from 'react'
import { useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import { GroupHeader, InputForm } from '@/components/ui/Forms'
import {
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
} from '@/components/ui/InputGroup'
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/ToggleGroup'

const iec = { units: 'iec' as const, precision: 1 }

type MemoryUnit = 'MiB' | 'GiB'

/** Memory amount input with a MiB/GiB display toggle. The form value is always
 * stored in MiB; GiB is a convenience conversion for entry. */
const MemoryAmountField = () => {
    const { t } = useLingui()
    const [unit, setUnit] = useState<MemoryUnit>('MiB')

    const toDisplay = (mib: number | string) => {
        if (mib === '' || mib === null || mib === undefined) return ''
        const n = Number(mib)
        if (Number.isNaN(n)) return ''
        return unit === 'MiB'
            ? String(n)
            : String(Math.round((n / 1024) * 100) / 100)
    }

    return (
        <FormField
            name={'memory'}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>
                        <Trans>Amount</Trans>
                    </FormLabel>
                    <InputGroup>
                        <FormControl>
                            <InputGroupInput
                                name={field.name}
                                type={'number'}
                                inputMode={'numeric'}
                                value={toDisplay(field.value as never)}
                                onBlur={field.onBlur}
                                onChange={e => {
                                    const v = e.target.value
                                    if (v === '') return field.onChange('')
                                    const num = Number(v)
                                    if (Number.isNaN(num)) return
                                    field.onChange(
                                        unit === 'MiB'
                                            ? Math.round(num)
                                            : Math.round(num * 1024)
                                    )
                                }}
                            />
                        </FormControl>
                        {/* py-0 overrides the addon's default py-1.5, which
                            would make this 36px tall inside the h-8 group. */}
                        <InputGroupAddon
                            align={'inline-end'}
                            className={'py-0'}
                        >
                            {/* nova's smallest toggle size is h-7, still too
                                tall for an addon in an h-8 group, so the item
                                height/padding is overridden down to h-5. */}
                            <ToggleGroup
                                spacing={0}
                                multiple={false}
                                value={[unit]}
                                onValueChange={value => {
                                    const next = value[0]
                                    if (next) setUnit(next as MemoryUnit)
                                }}
                                aria-label={t`Memory unit`}
                            >
                                {(['MiB', 'GiB'] as const).map(u => (
                                    <ToggleGroupItem
                                        key={u}
                                        value={u}
                                        className={
                                            'text-muted-foreground aria-pressed:text-foreground h-5 min-w-0 px-1.5 text-xs leading-none'
                                        }
                                    >
                                        {u}
                                    </ToggleGroupItem>
                                ))}
                            </ToggleGroup>
                        </InputGroupAddon>
                    </InputGroup>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

/**
 * What the two memory fields add up to: the memory servers can be given, the
 * physical part in the memory colour and the overallocation after it, lighter.
 */
const MemoryResult = () => {
    const memory = useWatch({ name: 'memory' })
    const memoryOverallocate = useWatch({ name: 'memoryOverallocate' })

    const memBytes = Number(memory) * 1024 * 1024
    const over = Number(memoryOverallocate)

    const hasMemory = Number.isFinite(memBytes) && memBytes > 0
    const overPct = Number.isFinite(over) && over > 0 ? over : 0
    const totalBytes = memBytes * (1 + overPct / 100)
    const basePct = hasMemory ? (memBytes / totalBytes) * 100 : 0

    const usable = byteSize(hasMemory ? totalBytes : 0, iec)
    const physical = byteSize(hasMemory ? memBytes : 0, iec)
    const usableSize = `${usable.value} ${usable.unit}`
    const physicalSize = `${physical.value} ${physical.unit}`

    return (
        <div className={'flex flex-col gap-2.5'}>
            <div
                className={
                    'flex flex-wrap items-baseline justify-between gap-x-4'
                }
            >
                <span className={'text-muted-foreground'}>
                    <Trans>Servers can be given</Trans>
                </span>
                <span className={'text-muted-foreground tabular-nums'}>
                    {hasMemory && overPct > 0 ? (
                        <Trans>
                            <span className={'text-foreground font-medium'}>
                                {usableSize}
                            </span>{' '}
                            from {physicalSize}
                        </Trans>
                    ) : hasMemory ? (
                        <span className={'text-foreground font-medium'}>
                            {usableSize}
                        </span>
                    ) : (
                        <span className={'text-faint'}>
                            <Trans>None</Trans>
                        </span>
                    )}
                </span>
            </div>
            {/* Empty leaves the track bare: filling it would draw a full bar of
                overcommit for a node with no memory entered yet. */}
            <div
                className={
                    'bg-segment flex h-1 w-full overflow-hidden rounded-[2px]'
                }
            >
                {hasMemory && (
                    <>
                        <span
                            className={'bg-chart-memory'}
                            style={{ width: `${basePct}%` }}
                        />
                        <span
                            className={'bg-chart-memory opacity-35'}
                            style={{ width: `${100 - basePct}%` }}
                        />
                    </>
                )}
            </div>
        </div>
    )
}

const ProcessorTag = () => {
    const cpuCount = useWatch({ name: 'cpuCount' })
    const n = Number(cpuCount)
    if (!Number.isFinite(n) || n <= 0) return null
    return (
        <span className={'text-hint text-muted-foreground tabular-nums'}>
            {n} vCPU
        </span>
    )
}

/**
 * The node's declared capacity. Identical on create and edit (a saved node's
 * numbers mean exactly what a new node's do), so this section takes no mode.
 */
const SpecificationsSection = () => {
    const { t } = useLingui()

    return (
        <Card className={'@container'}>
            <CardHeader>
                <CardTitle>
                    <Trans>Capacity</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex flex-col gap-6'}>
                <div>
                    <GroupHeader
                        icon={<IconCpu className={'size-4'} />}
                        title={t`Processor`}
                        aside={<ProcessorTag />}
                    />
                    {/* Only cpuCount and the overallocation are enforced
                    (app/Rules/HasSufficientCPU.php); sockets and cores are
                    recorded for reference. The
                    descriptions say so, since three peer number boxes otherwise
                    imply all three carry equal weight. */}
                    <div className={'grid grid-cols-1 gap-3 @lg:grid-cols-4'}>
                        <InputForm
                            name={'socketCount'}
                            label={t`Sockets`}
                            type={'number'}
                            description={t`For reference.`}
                        />
                        <InputForm
                            name={'coreCount'}
                            label={t`Cores`}
                            type={'number'}
                            description={t`For reference.`}
                        />
                        <InputForm
                            name={'cpuCount'}
                            label={t`CPUs`}
                            type={'number'}
                            description={t`Threads. Caps a server’s vCPUs.`}
                        />
                        <InputForm
                            name={'cpuOverallocate'}
                            label={t`Overallocation`}
                            type={'number'}
                            suffix={'%'}
                            placeholder={t`No limit`}
                            description={t`Caps all servers’ vCPUs together.`}
                        />
                    </div>
                </div>

                <div className={'flex flex-col gap-4'}>
                    <div>
                        <GroupHeader
                            icon={<IconDeviceSdCard className={'size-4'} />}
                            title={t`Memory`}
                        />
                        <div
                            className={
                                'grid grid-cols-1 gap-3 @lg:grid-cols-[1fr_10rem]'
                            }
                        >
                            <MemoryAmountField />
                            <InputForm
                                name={'memoryOverallocate'}
                                label={t`Overallocation`}
                                type={'number'}
                                suffix={'%'}
                            />
                        </div>
                    </div>
                    <MemoryResult />
                </div>
            </CardContent>
        </Card>
    )
}

export default SpecificationsSection
