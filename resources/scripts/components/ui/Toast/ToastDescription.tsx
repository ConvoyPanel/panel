import { cn } from '@/utils'
import { Toast as ToastPrimitive } from '@base-ui/react/toast'

const ToastDescription = ({
    className,
    ...props
}: ToastPrimitive.Description.Props) => (
    <ToastPrimitive.Description
        data-slot={'toast-description'}
        className={cn(
            'text-meta text-muted-foreground tabular-nums',
            className
        )}
        {...props}
    />
)
ToastDescription.displayName = 'ToastDescription'

export default ToastDescription
