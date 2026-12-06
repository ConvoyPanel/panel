import { useNodes } from '@/features/nodes/api.ts'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { cn } from '@/utils'
import { Select as SelectPrimitive } from '@base-ui/react/select'
import { IconSelector, IconX } from '@tabler/icons-react'

import {
    fieldFocus,
    fieldInvalid,
    fieldSurface,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'
import {
    FormControl,
    FormField,
    FormItem,
    FormMessage,
} from '@/components/ui/Form'
import { Select, SelectContent, SelectItem } from '@/components/ui/Select'

/** A node a policy covers, as a chip in the field (New policy board). */
const NodeChip = ({
    name,
    onRemove,
}: {
    name: string
    onRemove: () => void
}) => (
    <span className='bg-hover text-foreground text-hint inline-flex h-6 items-center gap-1.5 rounded-[6px] pr-1 pl-[3px] whitespace-nowrap'>
        <NodeMark className='bg-card shadow-card' />
        {name}
        <span
            role='button'
            tabIndex={-1}
            aria-label={`Remove ${name}`}
            className='text-faint hover:text-foreground grid size-4 place-items-center'
            // The chip sits inside the trigger; removing it must not open the
            // list.
            onPointerDown={event => event.stopPropagation()}
            onClick={event => {
                event.stopPropagation()
                onRemove()
            }}
        >
            <IconX className='size-3' stroke={2} />
        </span>
    </span>
)

interface Props {
    /** Names already known for the policy's nodes, until the list loads. */
    known?: { id: number; name: string }[]
}

/**
 * The nodes a "Selected nodes" policy covers: chips in a field that opens
 * the node list (New policy board). Value is `nodeIds`.
 */
const NodesField = ({ known = [] }: Props) => {
    const { data } = useNodes({ perPage: 100 })
    const nodes = data?.items ?? []

    const nameOf = (id: number) =>
        nodes.find(node => node.id === id)?.displayName ??
        known.find(node => node.id === id)?.name ??
        `Node ${id}`

    return (
        <FormField
            name='nodeIds'
            render={({ field, fieldState }) => {
                const value = field.value as number[]

                return (
                    <FormItem className='-mt-2'>
                        <Select
                            multiple
                            modal={false}
                            value={value}
                            onValueChange={next =>
                                field.onChange(next as number[])
                            }
                        >
                            <FormControl>
                                <SelectPrimitive.Trigger
                                    aria-label='Nodes'
                                    aria-invalid={!!fieldState.error}
                                    className={cn(
                                        fieldSurface,
                                        fieldFocus,
                                        fieldInvalid,
                                        fieldTransition,
                                        'data-popup-open:shadow-focus flex min-h-9 w-full items-center gap-1.5 py-1.5 pr-2.5 pl-1.5 text-left text-sm'
                                    )}
                                >
                                    <span className='flex flex-1 flex-wrap gap-1.5'>
                                        {value.length === 0 ? (
                                            <span className='text-faint pl-1.5'>
                                                Pick nodes
                                            </span>
                                        ) : (
                                            value.map(id => (
                                                <NodeChip
                                                    key={id}
                                                    name={nameOf(id)}
                                                    onRemove={() =>
                                                        field.onChange(
                                                            value.filter(
                                                                other =>
                                                                    other !== id
                                                            )
                                                        )
                                                    }
                                                />
                                            ))
                                        )}
                                    </span>
                                    <SelectPrimitive.Icon
                                        render={
                                            <IconSelector className='text-faint pointer-events-none size-3.5 shrink-0' />
                                        }
                                    />
                                </SelectPrimitive.Trigger>
                            </FormControl>
                            <SelectContent alignItemWithTrigger={false}>
                                {nodes.map(node => (
                                    <SelectItem key={node.id} value={node.id}>
                                        <NodeMark />
                                        {node.displayName}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <FormMessage />
                    </FormItem>
                )
            }}
        />
    )
}

export default NodesField
