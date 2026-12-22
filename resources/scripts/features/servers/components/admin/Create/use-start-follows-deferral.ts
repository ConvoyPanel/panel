import { useEffect, useRef } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

/**
 * Handing the OS choice to the owner means nothing is built now, so there is
 * nothing to start; taking it back restores the build.
 */
const useStartFollowsDeferral = () => {
    const { setValue } = useFormContext()
    const deferredOsSelection = useWatch({ name: 'deferredOsSelection' })
    const wasDeferred = useRef(deferredOsSelection)

    useEffect(() => {
        if (wasDeferred.current === deferredOsSelection) return

        wasDeferred.current = deferredOsSelection
        setValue('shouldStartOnCompletion', !deferredOsSelection)
    }, [deferredOsSelection, setValue])
}

export default useStartFollowsDeferral
