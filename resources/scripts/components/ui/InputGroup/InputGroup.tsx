import { cn } from '@/utils'
import { type VariantProps, cva } from 'class-variance-authority'
import * as React from 'react'

import { Button } from '@/components/ui/Button'
import {
    fieldDisabledWithin,
    fieldInvalidWithin,
    fieldSurface,
    fieldText,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'

/**
 * InputGroup: one field surface holding an `InputGroupInput` (or
 * `InputGroupTextarea`) plus leading or trailing `InputGroupAddon`s, such as a
 * unit (`GiB`), a search icon or an inline button.
 *
 * The group owns the surface (fill, ring, focus, invalid, off) and the control
 * inside is bare, so the focus ring wraps the unit with the value.
 *
 * A group holding a button gets the field-group radius (10): the 28px button
 * sits 4px from the top, right and bottom edges, and an inner radius of 6 plus
 * that 4px gap is 10 (Components board, "Address").
 */

const InputGroup = ({ className, ...props }: React.ComponentProps<'div'>) => (
    <div
        data-slot='input-group'
        role='group'
        className={cn(
            fieldSurface,
            fieldTransition,
            fieldInvalidWithin,
            fieldDisabledWithin,
            'group/input-group relative flex h-9 w-full min-w-0 items-center outline-none',
            'has-[[data-slot=input-group-control]:focus-visible]:shadow-focus',
            'has-[>[data-slot=input-group-addon]>button]:rounded-menu',
            'has-[>[data-align=block-end]]:h-auto has-[>[data-align=block-end]]:flex-col has-[>[data-align=block-start]]:h-auto has-[>[data-align=block-start]]:flex-col has-[>textarea]:h-auto',
            'has-[>[data-align=block-end]]:[&>input]:pt-3 has-[>[data-align=block-start]]:[&>input]:pb-3',
            // The gap between a value and its unit, or an icon and the text,
            // is the addon's own padding (8px); the control drops its side.
            'has-[>[data-align=inline-end]]:[&>[data-slot=input-group-control]]:pr-0 has-[>[data-align=inline-start]]:[&>[data-slot=input-group-control]]:pl-0',
            className
        )}
        {...props}
    />
)

const inputGroupAddonVariants = cva(
    "flex h-auto cursor-text items-center justify-center gap-2 text-hint font-normal text-faint select-none group-has-disabled/input-group:cursor-not-allowed [&>kbd]:rounded-[calc(var(--radius-control)-4px)] [&>svg:not([class*='size-'])]:size-[15px]",
    {
        variants: {
            align: {
                // 10px to the icon and 8px after it (Servers board, search).
                'inline-start':
                    'order-first pr-2 pl-2.5 has-[>button]:pl-1 has-[>kbd]:pl-1.5',
                // 8px after the value, 12px to the edge; 4px around a button.
                'inline-end':
                    'order-last pr-3 pl-2 has-[>button]:pr-1 has-[>kbd]:pr-1.5',
                'block-start':
                    'order-first w-full justify-start px-3 pt-2 group-has-[>input]/input-group:pt-2 [.border-b]:pb-2',
                'block-end':
                    'order-last w-full justify-start px-3 pb-2 group-has-[>input]/input-group:pb-2 [.border-t]:pt-2',
            },
        },
        defaultVariants: {
            align: 'inline-start',
        },
    }
)

const InputGroupAddon = ({
    className,
    align = 'inline-start',
    ...props
}: React.ComponentProps<'div'> &
    VariantProps<typeof inputGroupAddonVariants>) => (
    <div
        role='group'
        data-slot='input-group-addon'
        data-align={align}
        className={cn(inputGroupAddonVariants({ align }), className)}
        onClick={e => {
            if ((e.target as HTMLElement).closest('button')) {
                return
            }
            e.currentTarget.parentElement?.querySelector('input')?.focus()
        }}
        {...props}
    />
)

const inputGroupButtonVariants = cva(
    'flex items-center gap-1.5 text-hint shadow-none',
    {
        variants: {
            size: {
                // A 28px text button, 4px inside the 36px group.
                'xs': "h-7 rounded-tile px-2 [&>svg:not([class*='size-'])]:size-3.5",
                'sm': 'h-7 rounded-tile px-2.5',
                // The 28px square, 4px inside the 36px group (a copy button).
                'icon-xs':
                    "size-7 rounded-tile p-0 has-[>svg]:p-0 [&>svg:not([class*='size-'])]:size-3.5",
                'icon-sm': 'size-7 rounded-tile p-0 has-[>svg]:p-0',
            },
        },
        defaultVariants: {
            size: 'xs',
        },
    }
)

const InputGroupButton = ({
    className,
    type = 'button',
    variant = 'ghost',
    size = 'xs',
    ...props
}: Omit<React.ComponentProps<typeof Button>, 'size' | 'type'> &
    VariantProps<typeof inputGroupButtonVariants> & {
        type?: 'button' | 'submit' | 'reset'
    }) => (
    <Button
        type={type}
        data-size={size}
        variant={variant}
        className={cn(inputGroupButtonVariants({ size }), className)}
        {...props}
    />
)

const InputGroupText = ({
    className,
    ...props
}: React.ComponentProps<'span'>) => (
    <span
        className={cn(
            "text-hint text-faint flex items-center gap-2 [&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4",
            className
        )}
        {...props}
    />
)

/** The bare control inside the group: the group draws the field around it. */
const bareControl = cn(
    fieldText,
    'min-w-0 flex-1 bg-transparent outline-none disabled:cursor-not-allowed disabled:text-faint'
)

const InputGroupInput = ({
    className,
    ...props
}: React.ComponentProps<'input'>) => (
    <input
        data-slot='input-group-control'
        className={cn(bareControl, 'h-full px-3', className)}
        {...props}
    />
)

const InputGroupTextarea = ({
    className,
    ...props
}: React.ComponentProps<'textarea'>) => (
    <textarea
        data-slot='input-group-control'
        className={cn(
            bareControl,
            'field-sizing-content min-h-16 resize-none px-3 py-2',
            className
        )}
        {...props}
    />
)

export {
    InputGroup,
    InputGroupAddon,
    InputGroupButton,
    InputGroupText,
    InputGroupInput,
    InputGroupTextarea,
}
