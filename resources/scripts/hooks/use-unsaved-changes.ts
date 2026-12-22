import { useLingui } from '@lingui/react/macro'
import { useBlocker } from '@tanstack/react-router'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'

/**
 * Asks before a page with unsaved changes is left, by a link, by going back or
 * by closing the tab. For changes that would take work to make again; the
 * browser words its own question for a closed tab.
 */
const useUnsavedChanges = (hasChanges: boolean) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)

    useBlocker({
        disabled: !hasChanges,
        enableBeforeUnload: hasChanges,
        shouldBlockFn: async ({ current, next }) => {
            // Search and hash changes keep the page, and its changes, mounted.
            if (current.pathname === next.pathname) return false

            return !(await confirm({
                title: t`Leave without saving?`,
                description: t`Your changes to this page will be lost.`,
                confirmText: t`Leave`,
                cancelText: t`Stay`,
                confirmButton: { variant: 'destructive' },
                placement: 'center',
            }))
        },
    })
}

export default useUnsavedChanges
