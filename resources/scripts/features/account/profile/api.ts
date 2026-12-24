import { rawDataToAuthenticatedUser } from '@/features/auth/transforms.ts'
import { AuthenticatedUser } from '@/types/user.ts'
import AvatarController from '@/wayfinder/actions/App/Http/Controllers/Client/Account/AvatarController'
import LocaleController from '@/wayfinder/actions/App/Http/Controllers/Client/Account/LocaleController'
import ProfileController from '@/wayfinder/actions/App/Http/Controllers/Client/Account/ProfileController'
import { t } from '@lingui/core/macro'
import axios from 'axios'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'

export const profileSchema = z.object({
    name: z
        .string()
        .min(1, { error: () => t`A display name is required` })
        .max(191),
})

/** `confirmation` is typed only where the panel can't send a link instead. */
export const emailSchema = (needsLink: boolean) =>
    z
        .object({
            email: z
                .string()
                .email({ error: () => t`Enter a valid email address` })
                .max(191),
            confirmation: z.string(),
        })
        .refine(
            ({ email, confirmation }) => needsLink || confirmation === email,
            {
                error: () => t`The addresses don't match`,
                path: ['confirmation'],
            }
        )

export type EmailInput = z.infer<ReturnType<typeof emailSchema>>

/** Kept in step with the `mimes` rule the upload endpoint validates against. */
export const AVATAR_ACCEPT = 'image/jpeg,image/png,image/webp,image/gif'

/** The 10MB ceiling from UpdateAvatarRequest, checked before we send the bytes. */
export const AVATAR_MAX_BYTES = 10 * 1024 * 1024

/** The square the user framed, in the source picture's own pixels. */
export interface AvatarCrop {
    x: number
    y: number
    size: number
}

export const updateProfile = async (
    payload: z.infer<typeof profileSchema>
): Promise<AuthenticatedUser> => {
    const { data } = await apiFetch<DataResponse<any>>(
        ProfileController.update(),
        {
            body: payload,
        }
    )

    return rawDataToAuthenticatedUser(data)
}

export const updateLocale = async (
    locale: string | null
): Promise<AuthenticatedUser> => {
    const { data } = await apiFetch<DataResponse<any>>(
        LocaleController.update(),
        { body: { locale } }
    )

    return rawDataToAuthenticatedUser(data)
}

/**
 * With a mail server the address only changes once the link sent to it is
 * opened: until then the account that comes back has it as `pendingEmail`.
 */
export const updateEmail = async ({
    email,
    confirmation,
}: EmailInput): Promise<AuthenticatedUser> => {
    const { data } = await apiFetch<DataResponse<any>>(
        ProfileController.updateEmail(),
        { body: { email, email_confirmation: confirmation || undefined } }
    )

    return rawDataToAuthenticatedUser(data)
}

/**
 * Sent as multipart rather than through `apiFetch`, which serializes its body
 * as JSON. The panel keeps only the re-encoded result, so the response is the
 * account as it now stands rather than anything about the file that was sent.
 */
export const uploadAvatar = async (
    file: File,
    crop?: AvatarCrop
): Promise<AuthenticatedUser> => {
    const body = new FormData()
    body.append('avatar', file)

    if (crop) {
        body.append('crop_x', String(crop.x))
        body.append('crop_y', String(crop.y))
        body.append('crop_size', String(crop.size))
    }

    const route = AvatarController.store()
    const { data } = await axios.request<DataResponse<any>>({
        url: route.url,
        method: route.method,
        data: body,
        headers: { 'Content-Type': 'multipart/form-data' },
    })

    return rawDataToAuthenticatedUser(data.data)
}

export const removeAvatar = async (): Promise<AuthenticatedUser> => {
    const { data } = await apiFetch<DataResponse<any>>(
        AvatarController.destroy()
    )

    return rawDataToAuthenticatedUser(data)
}
