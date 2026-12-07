import { useEffect, useRef } from 'react'
import { UseFormReturn, useWatch } from 'react-hook-form'

import { hostnameFrom } from './form'

/**
 * Keep the hostname made from the name until someone types one of their own.
 * The quick dialog never asks for it; the stepped page and the import
 * wizard show it prefilled.
 */
const useHostnameFromName = <T extends { name: string; hostname: string }>(
    form: UseFormReturn<T, unknown, any>
) => {
    const fields = form as unknown as UseFormReturn<
        { name: string; hostname: string },
        unknown,
        any
    >

    const name = useWatch({ control: fields.control, name: 'name' })
    // The hostname this hook last wrote. Anything else in the field was typed.
    const written = useRef(hostnameFrom(fields.getValues('name') ?? ''))

    useEffect(() => {
        const current = fields.getValues('hostname') ?? ''
        if (current !== '' && current !== written.current) return

        const next = hostnameFrom(name ?? '')
        written.current = next
        if (next !== current) fields.setValue('hostname', next)
    }, [name, fields])
}

export default useHostnameFromName
