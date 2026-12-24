import { Toast as ToastPrimitive } from '@base-ui/react/toast'

import Toast from './Toast'
import ToastAction from './ToastAction'
import ToastContent from './ToastContent'
import ToastDescription from './ToastDescription'
import ToastIcon from './ToastIcon'
import ToastTitle from './ToastTitle'
import ToastViewport from './ToastViewport'
import toast from './toast-manager'

/*
 * No close button: a toast leaves on its own timer, on Escape, or with a
 * swipe, and the Frost board's card has room for one action only.
 * `ToastClose` is still exported for a toast that has to stay until it is
 * dismissed.
 */
const ToastList = () => {
    const { toasts } = ToastPrimitive.useToastManager()

    return toasts.map(item => (
        <Toast
            key={item.id}
            toast={item}
            swipeDirection={['down', 'right', 'up']}
        >
            <ToastContent>
                <ToastIcon type={item.type} />
                <div className={'mr-1.5 flex min-w-0 flex-1 flex-col'}>
                    <ToastTitle />
                    <ToastDescription />
                </div>
                <ToastAction />
            </ToastContent>
        </Toast>
    ))
}

// Mount once at the root. It has no required children — the module-level manager
// is what connects `toast.add()` from anywhere in the app to this viewport.
const Toaster = ({
    children,
    toastManager = toast,
    ...props
}: ToastPrimitive.Provider.Props) => (
    <ToastPrimitive.Provider toastManager={toastManager} {...props}>
        {children}
        <ToastPrimitive.Portal data-slot={'toast-portal'}>
            <ToastViewport>
                <ToastList />
            </ToastViewport>
        </ToastPrimitive.Portal>
    </ToastPrimitive.Provider>
)
Toaster.displayName = 'Toaster'

export default Toaster
