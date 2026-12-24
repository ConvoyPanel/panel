import { cn } from '@/utils'
import {
    type ComponentProps,
    type ReactElement,
    type ReactNode,
    useLayoutEffect,
    useReducer,
    useRef,
} from 'react'

import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/Dialog'
import {
    Drawer,
    DrawerClose,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
    DrawerTrigger,
} from '@/components/ui/Drawer'
import FormErrors from '@/components/ui/Form/FormErrors.tsx'

import DiscardQuestion from './DiscardQuestion'
import {
    ResponsiveDialogProvider,
    useIsDesktopDialog,
} from './ResponsiveDialogContext'

/**
 * Dialog and Drawer expose slightly different popup *state* to the function form
 * of className (Dialog has `nestedDialogOpen`, Drawer has swipe state), so the
 * shared parts take the plain-string className every consumer here actually
 * uses. Reach for the underlying family directly if you need state-driven
 * styling.
 */
type SharedProps<T> = Omit<T, 'className' | 'render'> & {
    className?: string
    /** Element form only — the state-function form differs between the two families. */
    render?: ReactElement
}

/**
 * The two roots report different `onOpenChange` reasons (a drawer can close by
 * swipe), so the shared root exposes the boolean every consumer here uses. Reach
 * for Dialog/Drawer directly if you need the reason.
 */
interface ResponsiveDialogProps {
    open?: boolean
    defaultOpen?: boolean
    onOpenChange?: (open: boolean) => void
    /**
     * After the open or close transition ends. Clear what the dialog showed
     * here, not in `onOpenChange`, or it empties while the popup fades out.
     */
    onOpenChangeComplete?: (open: boolean) => void
    modal?: boolean
    children?: ReactNode
}

/** Dialog on desktop, Drawer on mobile. Both Base UI, so props line up. */
const ResponsiveDialog = ({ children, ...props }: ResponsiveDialogProps) => (
    <ResponsiveDialogProvider>
        <ResponsiveDialogRoot {...props}>{children}</ResponsiveDialogRoot>
    </ResponsiveDialogProvider>
)

const isEmpty = (node: ReactNode): boolean =>
    Array.isArray(node)
        ? node.every(isEmpty)
        : node === null || node === undefined || typeof node === 'boolean'

/**
 * The children, or the last ones there were until the close has finished. A
 * caller that renders its content only for the row or section being edited
 * (`{editing && <EditContent />}`) drops it in the render that closes the
 * dialog, and without its popup the dialog would vanish instead of closing.
 */
const useKeptChildren = (children: ReactNode) => {
    const last = useRef<ReactNode>(null)
    const [, refresh] = useReducer((count: number) => count + 1, 0)

    useLayoutEffect(() => {
        if (!isEmpty(children)) last.current = children
    })

    const forget = () => {
        last.current = null
        refresh()
    }

    return [isEmpty(children) ? last.current : children, forget] as const
}

const ResponsiveDialogRoot = ({
    children,
    onOpenChange,
    onOpenChangeComplete,
    ...props
}: ResponsiveDialogProps) => {
    const isDesktop = useIsDesktopDialog()
    const [content, forgetContent] = useKeptChildren(children)
    const Root = isDesktop ? Dialog : Drawer

    return (
        <Root
            onOpenChange={(open: boolean) => onOpenChange?.(open)}
            onOpenChangeComplete={(open: boolean) => {
                if (!open) forgetContent()

                onOpenChangeComplete?.(open)
            }}
            {...props}
        >
            {content}
        </Root>
    )
}

const ResponsiveDialogTrigger = (
    props: SharedProps<ComponentProps<typeof DialogTrigger>>
) => {
    const Trigger = useIsDesktopDialog() ? DialogTrigger : DrawerTrigger

    return <Trigger {...props} />
}

const ResponsiveDialogClose = (
    props: SharedProps<ComponentProps<typeof DialogClose>>
) => {
    const Close = useIsDesktopDialog() ? DialogClose : DrawerClose

    return <Close {...props} />
}

/**
 * A drawer shows its close button only when it has no buttons at the bottom,
 * and it always rises from the bottom edge, so `placement` is dropped there.
 */
const ResponsiveDialogContent = ({
    showCloseButton,
    placement,
    children,
    ...props
}: SharedProps<
    Omit<
        ComponentProps<typeof DialogContent>,
        'placement' | 'surface' | 'backdropClassName'
    >
> & {
    /** `trigger` grows a short chooser out of its button on desktop. */
    placement?: 'center' | 'trigger'
}) => {
    const isDesktop = useIsDesktopDialog()
    const Content = isDesktop ? DialogContent : DrawerContent

    return (
        <Content
            {...props}
            showCloseButton={showCloseButton}
            {...(isDesktop ? { placement } : {})}
        >
            {children}
            <DiscardQuestion />
        </Content>
    )
}

const ResponsiveDialogTitle = (
    props: SharedProps<ComponentProps<typeof DialogTitle>>
) => {
    const Title = useIsDesktopDialog() ? DialogTitle : DrawerTitle

    return <Title {...props} />
}

const ResponsiveDialogDescription = (
    props: SharedProps<ComponentProps<typeof DialogDescription>>
) => {
    const Description = useIsDesktopDialog()
        ? DialogDescription
        : DrawerDescription

    return <Description {...props} />
}

interface SlotProps {
    className?: string
    children?: ReactNode
}

interface FooterProps extends SlotProps {
    /** A quieter action on the left of the dialog footer (DialogFooter). */
    secondary?: ReactNode
}

// Header and footer pick a side the same way every other part here does. The
// Dialog/Drawer parts own the values, so there is one place to change a look.
const ResponsiveDialogHeader = (props: SlotProps) => {
    const Header = useIsDesktopDialog() ? DialogHeader : DrawerHeader

    return <Header {...props} />
}

const ResponsiveDialogFooter = (props: FooterProps) => {
    const Footer = useIsDesktopDialog() ? DialogFooter : DrawerFooter

    return (
        <>
            <FormErrors className={'shrink-0 px-4 md:px-0'} />
            <Footer {...props} />
        </>
    )
}

const ResponsiveDialogBody = ({ className, ...props }: SlotProps) => (
    <div
        data-slot={'responsive-dialog-body'}
        // The drawer popup has no padding of its own, so the body supplies it
        // and needs the bottom inset too, or the last row sits flush against
        // the footer. On desktop the popup's own `p-5` and `gap-4` already do
        // this, hence md:pb-0.
        //
        // In a drawer it scrolls, and an edge with more behind it fades.
        // Browsers that can't tell the position would fade both all the time.
        className={cn(
            'max-md:supports-[animation-timeline:scroll()]:scroll-fade-y px-4 pb-4 md:px-0 md:pb-0',
            className
        )}
        {...props}
    />
)

export {
    ResponsiveDialog,
    ResponsiveDialogTrigger,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogHeader,
    ResponsiveDialogFooter,
    ResponsiveDialogTitle,
    ResponsiveDialogDescription,
    ResponsiveDialogBody,
}
