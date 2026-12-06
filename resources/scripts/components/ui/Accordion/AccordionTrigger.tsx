import { cn } from '@/utils'
import * as AccordionPrimitive from '@radix-ui/react-accordion'
import { IconChevronDown } from '@tabler/icons-react'
import { ComponentPropsWithoutRef, ElementRef, forwardRef } from 'react'

const AccordionTrigger = forwardRef<
    ElementRef<typeof AccordionPrimitive.Trigger>,
    ComponentPropsWithoutRef<typeof AccordionPrimitive.Trigger>
>(({ className, children, ...props }, ref) => (
    <AccordionPrimitive.Header className='flex'>
        <AccordionPrimitive.Trigger
            ref={ref}
            className={cn(
                'text-foreground focus-visible:shadow-focus rounded-control flex flex-1 items-center justify-between gap-2 py-3 text-left text-sm font-medium outline-none [&[data-state=open]>svg]:rotate-180',
                className
            )}
            {...props}
        >
            {children}
            <IconChevronDown
                aria-hidden
                className='text-faint size-4 shrink-0 transition-transform duration-200 motion-reduce:transition-none'
            />
        </AccordionPrimitive.Trigger>
    </AccordionPrimitive.Header>
))
AccordionTrigger.displayName = AccordionPrimitive.Trigger.displayName

export default AccordionTrigger
