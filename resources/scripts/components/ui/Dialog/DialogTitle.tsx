import { cn } from '@/utils'
import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'

const DialogTitle = ({ className, ...props }: DialogPrimitive.Title.Props) => (
    <DialogPrimitive.Title
        data-slot={'dialog-title'}
        // 16/24 medium ink, the NewServerQuick dialog's title.
        className={cn(
            'text-foreground text-base leading-6 font-medium',
            className
        )}
        {...props}
    />
)
DialogTitle.displayName = 'DialogTitle'

export default DialogTitle
