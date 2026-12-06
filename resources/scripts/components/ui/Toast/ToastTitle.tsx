import { cn } from '@/utils'
import { Toast as ToastPrimitive } from '@base-ui/react/toast'

const ToastTitle = ({ className, ...props }: ToastPrimitive.Title.Props) => (
    <ToastPrimitive.Title
        data-slot={'toast-title'}
        className={cn(
            'text-foreground text-sm leading-4 font-medium',
            className
        )}
        {...props}
    />
)
ToastTitle.displayName = 'ToastTitle'

export default ToastTitle
