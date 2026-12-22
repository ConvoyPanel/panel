import { PASSWORD_MAX_BYTES, PASSWORD_MIN_LENGTH } from '@/utils/password.ts'
import { t } from '@lingui/core/macro'
import { z } from 'zod'

/**
 * Mirrors App\Rules\PasswordPolicy: length only, no character composition. The breach check runs
 * server-side (it needs the network), so it arrives as a field error on submit rather than as a
 * criterion the strength indicator can tick off.
 */
const password = z
    .string()
    .min(PASSWORD_MIN_LENGTH, {
        error: () =>
            t`Password must be at least ${PASSWORD_MIN_LENGTH} characters`,
    })
    .refine(
        value => new TextEncoder().encode(value).length <= PASSWORD_MAX_BYTES,
        { error: () => t`Password must be at most ${PASSWORD_MAX_BYTES} bytes` }
    )

const baseUserSchema = z.object({
    name: z
        .string()
        .min(1, { error: () => t`A name is required` })
        .max(191),
    email: z.email({ error: () => t`Enter a valid email address` }).max(191),
    /**
     * Where the account came from. A guest exists only to hold a server somebody shared with it;
     * an admin changes this to promote one into a real customer, and the server refuses to demote
     * an account that owns servers.
     */
    type: z.enum(['standard', 'guest']),
    /** The admin role, as a string so the select can use `''` for "no admin access". */
    adminRoleId: z.string(),
    /** Blank clears it. */
    externalId: z
        .string()
        .trim()
        .max(191, { error: () => t`Must be at most 191 characters` }),
})

/**
 * Blank is meaningful on create: it means "invite them" — the account is made without a usable
 * password and the person on the other end chooses their own. That is the flow that exists so
 * nobody has to pick, or email, a password on someone else's behalf.
 */
export const createUserSchema = baseUserSchema.extend({
    password: z.literal('').or(password),
})

/**
 * The one field that differs between creating and editing: an existing account already has a
 * password, so a blank box means "leave it alone" rather than "no password".
 */
export const updateUserSchema = baseUserSchema.extend({
    password: z.literal('').or(password),
})

export type UserInput = z.infer<typeof createUserSchema>
