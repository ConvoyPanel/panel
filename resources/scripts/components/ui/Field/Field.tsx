import { cn } from '@/utils'
import { type VariantProps, cva } from 'class-variance-authority'
import { useMemo } from 'react'

import { Label } from '@/components/ui/Label'
import { Separator } from '@/components/ui/Separator'

/**
 * Field: shadcn's form-field primitive (base + style "nova") on the redesign's
 * measurements (Components board, "Fields"). `FieldGroup` puts 16px between
 * fields; inside a `Field` the label sits 6px above its control and a hint or
 * error 6px below it. Labels are 13/20 medium ink, hints 13/20 secondary,
 * errors 13/20 danger.
 */

const FieldSet = ({
    className,
    ...props
}: React.ComponentProps<'fieldset'>) => (
    <fieldset
        data-slot='field-set'
        className={cn(
            'flex flex-col gap-4 has-[>[data-slot=checkbox-group]]:gap-3 has-[>[data-slot=radio-group]]:gap-3',
            className
        )}
        {...props}
    />
)

const FieldLegend = ({
    className,
    variant = 'legend',
    ...props
}: React.ComponentProps<'legend'> & { variant?: 'legend' | 'label' }) => (
    <legend
        data-slot='field-legend'
        data-variant={variant}
        className={cn(
            'text-foreground data-[variant=label]:text-hint mb-1.5 font-medium data-[variant=legend]:text-sm',
            className
        )}
        {...props}
    />
)

const FieldGroup = ({ className, ...props }: React.ComponentProps<'div'>) => (
    <div
        data-slot='field-group'
        className={cn(
            'group/field-group @container/field-group flex w-full flex-col gap-4 data-[slot=checkbox-group]:gap-3 *:data-[slot=field-group]:gap-4',
            className
        )}
        {...props}
    />
)

const fieldVariants = cva('group/field flex w-full gap-1.5', {
    variants: {
        orientation: {
            vertical: 'flex-col *:w-full [&>.sr-only]:w-auto',
            horizontal:
                'flex-row items-center has-[>[data-slot=field-content]]:items-start *:data-[slot=field-label]:flex-auto has-[>[data-slot=field-content]]:[&>[role=checkbox],[role=radio]]:mt-px',
            responsive:
                'flex-col *:w-full @md/field-group:flex-row @md/field-group:items-center @md/field-group:*:w-auto @md/field-group:has-[>[data-slot=field-content]]:items-start @md/field-group:*:data-[slot=field-label]:flex-auto [&>.sr-only]:w-auto @md/field-group:has-[>[data-slot=field-content]]:[&>[role=checkbox],[role=radio]]:mt-px',
        },
    },
    defaultVariants: {
        orientation: 'vertical',
    },
})

const Field = ({
    className,
    orientation = 'vertical',
    ...props
}: React.ComponentProps<'div'> & VariantProps<typeof fieldVariants>) => (
    <div
        role='group'
        data-slot='field'
        data-orientation={orientation}
        className={cn(fieldVariants({ orientation }), className)}
        {...props}
    />
)

const FieldContent = ({ className, ...props }: React.ComponentProps<'div'>) => (
    <div
        data-slot='field-content'
        className={cn(
            'group/field-content flex flex-1 flex-col gap-0.5',
            className
        )}
        {...props}
    />
)

const FieldLabel = ({
    className,
    ...props
}: React.ComponentProps<typeof Label>) => (
    <Label
        data-slot='field-label'
        className={cn(
            'group/field-label peer/field-label flex w-fit gap-2 group-data-[disabled=true]/field:opacity-50',
            // A label wrapping a Field is a choice card, the same box as
            // the boxed CheckboxForm: a quiet 16% ring at rest, a firmer
            // 42% ring on the panel grey once its control is checked.
            'has-[>[data-slot=field]]:rounded-control has-[>[data-slot=field]]:bg-card has-[>[data-slot=field]]:w-full has-[>[data-slot=field]]:flex-col has-[>[data-slot=field]]:shadow-[0_0_0_1px_rgba(0,6,46,0.16)] has-[>[data-slot=field]]:transition-[box-shadow,background-color] has-[>[data-slot=field]]:duration-150 *:data-[slot=field]:px-3 *:data-[slot=field]:py-[11px]',
            'has-[>[data-slot=field]]:has-data-checked:bg-panel has-[>[data-slot=field]]:has-data-checked:shadow-[0_0_0_1px_rgba(0,6,46,0.42)]',
            'dark:has-[>[data-slot=field]]:has-data-checked:bg-hover dark:has-[>[data-slot=field]]:shadow-[0_0_0_1px_rgba(255,255,255,0.12)] dark:has-[>[data-slot=field]]:has-data-checked:shadow-[0_0_0_1px_rgba(255,255,255,0.4)]',
            className
        )}
        {...props}
    />
)

const FieldTitle = ({ className, ...props }: React.ComponentProps<'div'>) => (
    <div
        data-slot='field-label'
        className={cn(
            'text-foreground flex w-fit items-center gap-2 text-sm font-medium group-data-[disabled=true]/field:opacity-50',
            className
        )}
        {...props}
    />
)

const FieldDescription = ({
    className,
    ...props
}: React.ComponentProps<'p'>) => (
    <p
        data-slot='field-description'
        className={cn(
            'text-hint text-muted-foreground text-left font-normal group-has-data-horizontal/field:text-balance [[data-variant=legend]+&]:-mt-1.5',
            '[&>a]:text-foreground [&>a]:underline [&>a]:underline-offset-4',
            className
        )}
        {...props}
    />
)

const FieldSeparator = ({
    children,
    className,
    ...props
}: React.ComponentProps<'div'> & {
    children?: React.ReactNode
}) => (
    <div
        data-slot='field-separator'
        data-content={!!children}
        className={cn(
            'text-hint relative -my-2 h-5 group-data-[variant=outline]/field-group:-mb-2',
            className
        )}
        {...props}
    >
        <Separator className='absolute inset-0 top-1/2' />
        {children && (
            <span
                className='bg-card text-muted-foreground relative mx-auto block w-fit px-2'
                data-slot='field-separator-content'
            >
                {children}
            </span>
        )}
    </div>
)

const FieldError = ({
    className,
    children,
    errors,
    ...props
}: React.ComponentProps<'div'> & {
    errors?: Array<{ message?: string } | undefined>
}) => {
    const content = useMemo(() => {
        if (children) {
            return children
        }

        if (!errors?.length) {
            return null
        }

        const uniqueErrors = [
            ...new Map(errors.map(error => [error?.message, error])).values(),
        ]

        if (uniqueErrors?.length == 1) {
            return uniqueErrors[0]?.message
        }

        return (
            <ul className='ml-4 flex list-disc flex-col gap-1'>
                {uniqueErrors.map(
                    (error, index) =>
                        error?.message && <li key={index}>{error.message}</li>
                )}
            </ul>
        )
    }, [children, errors])

    if (!content) {
        return null
    }

    return (
        <div
            role='alert'
            data-slot='field-error'
            className={cn('text-hint text-danger-text font-normal', className)}
            {...props}
        >
            {content}
        </div>
    )
}

export {
    Field,
    fieldVariants,
    FieldLabel,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLegend,
    FieldSeparator,
    FieldSet,
    FieldContent,
    FieldTitle,
}
