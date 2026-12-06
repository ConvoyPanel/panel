import { createFileRoute } from '@tanstack/react-router'
import { z } from 'zod'

export const Route = createFileRoute('/_app/admin/_dashboard/servers/')({
    // Declared so a link can open the list filtered. The list reads it through
    // nuqs as a comma-separated list of status tokens.
    validateSearch: z.object({
        status: z.string().optional(),
    }),
})
