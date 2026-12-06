import { useEffect, useRef } from 'react'
import { UseFormReturn, useWatch } from 'react-hook-form'

import { type ServerFormInput, hostnameFrom } from './form'

/**
 * Keep the hostname made from the name until someone types one of their own.
 * The quick dialog never asks for it; the stepped page shows it prefilled.
 */
const useHostnameFromName = (
    form: UseFormReturn<ServerFormInput, unknown, any>
) => {
    const name = useWatch({ control: form.control, name: 'name' })
    // The hostname this hook last wrote. Anything else in the field was typed.
    const written = useRef(hostnameFrom(form.getValues('name') ?? ''))

    useEffect(() => {
        const current = form.getValues('hostname') ?? ''
        if (current !== '' && current !== written.current) return

        const next = hostnameFrom(name ?? '')
        written.current = next
        if (next !== current) form.setValue('hostname', next)
    }, [name, form])
}

export default useHostnameFromName
