import { cn } from '@/utils'
import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'

const DialogDescription = ({
    className,
    ...props
}: DialogPrimitive.Description.Props) => (
    <DialogPrimitive.Description
        data-slot={'dialog-description'}
        className={cn(
            'text-muted-foreground *:[a]:hover:text-foreground text-sm *:[a]:underline *:[a]:underline-offset-3',
            className
        )}
        {...props}
    />
)
DialogDescription.displayName = 'DialogDescription'

export default DialogDescription
