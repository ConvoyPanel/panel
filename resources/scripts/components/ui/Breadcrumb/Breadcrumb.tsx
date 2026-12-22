import { useLingui } from '@lingui/react/macro'
import { ComponentPropsWithoutRef, ReactNode, forwardRef } from 'react'

const Breadcrumb = forwardRef<
    HTMLElement,
    ComponentPropsWithoutRef<'nav'> & {
        separator?: ReactNode
    }
>(({ ...props }, ref) => {
    const { t } = useLingui()

    return <nav ref={ref} aria-label={t`Breadcrumb`} {...props} />
})
Breadcrumb.displayName = 'Breadcrumb'

export default Breadcrumb
