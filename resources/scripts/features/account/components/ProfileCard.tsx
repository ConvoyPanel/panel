import AvatarCropDialog from '@/features/account/components/AvatarCropDialog.tsx'
import EmailChangeDialog from '@/features/account/components/EmailChangeDialog.tsx'
import {
    AVATAR_ACCEPT,
    AVATAR_MAX_BYTES,
    type AvatarCrop,
    profileSchema,
    removeAvatar,
    updateLocale,
    updateProfile,
    uploadAvatar,
} from '@/features/account/profile/api.ts'
import { currentUserQueries, useUser } from '@/features/auth/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { AuthenticatedUser } from '@/types/user.ts'
import { cn } from '@/utils'
import { getApiErrorReason, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { ReactNode, useEffect, useRef, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { localeName } from '@/lib/i18n.ts'

import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardFooter } from '@/components/ui/Card'
import { settingRow } from '@/components/ui/Field/field-styles.ts'
import {
    Form,
    FormButton,
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import { Input } from '@/components/ui/Input'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'
import { toast } from '@/components/ui/Toast'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

/**
 * Shown under a field the operator has locked. Deliberately vague about who
 * the administrator is and why: the panel knows the switch is off, not what
 * upstream system it was turned off for.
 */
const MANAGED_NOTE = <Trans>Managed by an administrator.</Trans>

/**
 * A row of the profile card, in the settings rows' shape (Settings board): the
 * label and an optional note on the left at the card's 16px inset, the
 * control on the right, a hairline between rows. Stacks on a phone, where the
 * two halves no longer fit side by side.
 */
const rowClass = cn(
    settingRow,
    // 8px round a 36px field or avatar keeps every row at the switch rows' 52.
    'py-2 max-sm:flex-col max-sm:items-stretch max-sm:gap-2 max-sm:py-3'
)

const RowLabel = ({
    children,
    note,
}: {
    children: ReactNode
    note?: ReactNode
}) => (
    <div className={'flex min-w-0 flex-col gap-0.5'}>
        <span className={'text-foreground text-sm font-medium'}>
            {children}
        </span>
        {note && (
            <span className={'text-hint text-muted-foreground'}>{note}</span>
        )}
    </div>
)

/**
 * Saves as soon as a language is picked, then reloads: the server chooses the
 * language a page is served in, and everything already on screen is in the old
 * one. Left out while there is only one language to pick.
 */
const LanguageRow = () => {
    const { t, i18n } = useLingui()
    const { data: user } = useUser()
    const locales = window.SiteConfiguration?.locales ?? []

    const { mutate: save, isPending } = useMutation({
        mutationFn: updateLocale,
        onSuccess: () => window.location.reload(),
        onError: e =>
            toast.add({
                title: t`Couldn't change the language`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    if (locales.length < 2) return null

    const items = locales.map(locale => ({
        value: locale,
        label: localeName(locale),
    }))

    return (
        <div data-slot={'setting-row'} className={rowClass}>
            <RowLabel>
                <Trans>Language</Trans>
            </RowLabel>
            <Select
                items={items}
                value={user?.locale ?? i18n.locale}
                disabled={isPending}
                onValueChange={value => {
                    if (typeof value === 'string') save(value)
                }}
            >
                <SelectTrigger
                    className={'w-full sm:w-64'}
                    aria-label={t`Language`}
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {items.map(item => (
                        <SelectItem key={item.value} value={item.value}>
                            {item.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    )
}

const ProfileCard = () => {
    const { t } = useLingui()
    const { data: user } = useUser()
    const mutate = useQueryMutator<AuthenticatedUser>(currentUserQueries.all())
    const input = useRef<HTMLInputElement>(null)
    const [cropping, setCropping] = useState<File | null>(null)

    const canChangeName = user?.accountCapabilities.canChangeName ?? true
    const canChangeEmail = user?.accountCapabilities.canChangeEmail ?? true
    const pendingEmail = user?.pendingEmail
    const canChangeAvatar = user?.accountCapabilities.canChangeAvatar ?? true

    const form = useForm({
        resolver: zodResolver(profileSchema),
        defaultValues: { name: '' },
    })

    useEffect(() => {
        if (!user) return

        form.reset({ name: user.name })
    }, [form, user])

    const { mutateAsync: save } = useMutation({
        mutationFn: updateProfile,
        onSuccess: async updated => {
            await mutate(() => updated)
            toast.add({ title: t`Profile updated`, type: 'success' })
        },
    })

    const { mutateAsync: upload, isPending: uploading } = useMutation({
        mutationFn: ({ file, crop }: { file: File; crop: AvatarCrop }) =>
            uploadAvatar(file, crop),
        onSuccess: async updated => {
            await mutate(() => updated)
            setCropping(null)
            toast.add({ title: t`Picture updated`, type: 'success' })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't upload the picture`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const { mutateAsync: remove, isPending: removing } = useMutation({
        mutationFn: removeAvatar,
        onSuccess: async updated => {
            await mutate(() => updated)
            toast.add({ title: t`Picture removed`, type: 'success' })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't remove the picture`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const choose = (file?: File) => {
        if (!file) return

        // Checked here as well as on the server so a photo that is never going
        // to be accepted doesn't have to upload first to find out.
        if (file.size > AVATAR_MAX_BYTES) {
            toast.add({ title: t`Pictures must be under 10 MB`, type: 'error' })

            return
        }

        setCropping(file)
    }

    const submit = async (data: z.infer<typeof profileSchema>) => {
        try {
            await save(data)
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn't save the profile`,
                    description: getApiErrorReason(e),
                    type: 'error',
                })
            }
        }
    }

    return (
        <>
            <Card>
                <Form {...form}>
                    <form noValidate onSubmit={form.handleSubmit(submit)}>
                        {/* No title row: this is the only card on the page and
                            the heading above it already says Profile. */}
                        <CardContent variant={'flush'}>
                            <div data-slot={'setting-row'} className={rowClass}>
                                <RowLabel
                                    note={!canChangeAvatar && MANAGED_NOTE}
                                >
                                    <Trans>Picture</Trans>
                                </RowLabel>
                                {/* The picture stays whether or not it can be
                                    changed: a locked field still says what it
                                    holds. */}
                                <div className={'flex items-center gap-2'}>
                                    <UserAvatar
                                        name={user?.name}
                                        src={user?.avatarUrl}
                                        className={'mr-1 size-9 text-sm'}
                                    />
                                    {canChangeAvatar && (
                                        <>
                                            <input
                                                ref={input}
                                                type={'file'}
                                                accept={AVATAR_ACCEPT}
                                                className={'hidden'}
                                                onChange={event => {
                                                    choose(
                                                        event.target.files?.[0]
                                                    )
                                                    // Cleared so picking the
                                                    // same file twice still
                                                    // fires a change event.
                                                    event.target.value = ''
                                                }}
                                            />
                                            <Button
                                                variant={'outline'}
                                                size={'sm'}
                                                type={'button'}
                                                disabled={uploading || removing}
                                                onClick={() =>
                                                    input.current?.click()
                                                }
                                            >
                                                <Trans>Upload</Trans>
                                            </Button>
                                            {user?.avatarUrl ? (
                                                <Button
                                                    variant={'ghost'}
                                                    size={'sm'}
                                                    type={'button'}
                                                    loading={removing}
                                                    disabled={
                                                        uploading || removing
                                                    }
                                                    onClick={() =>
                                                        void remove().catch(
                                                            () => {}
                                                        )
                                                    }
                                                >
                                                    <Trans>Remove</Trans>
                                                </Button>
                                            ) : null}
                                        </>
                                    )}
                                </div>
                            </div>

                            {/* Locked still means shown: the name is the
                                account's own, and hiding it would leave the
                                card unable to say what it is called. */}
                            <FormField
                                control={form.control}
                                name={'name'}
                                render={({ field, formState }) => (
                                    <FormItem
                                        orientation={'horizontal'}
                                        data-slot={'setting-row'}
                                        className={rowClass}
                                    >
                                        <div
                                            className={
                                                'flex min-w-0 flex-col gap-0.5'
                                            }
                                        >
                                            <FormLabel className={'text-sm'}>
                                                <Trans>Display name</Trans>
                                            </FormLabel>
                                            {!canChangeName && (
                                                <span
                                                    className={
                                                        'text-hint text-muted-foreground'
                                                    }
                                                >
                                                    {MANAGED_NOTE}
                                                </span>
                                            )}
                                        </div>
                                        <div
                                            className={
                                                'flex w-full flex-col gap-1.5 sm:w-64'
                                            }
                                        >
                                            <FormControl>
                                                <Input
                                                    {...field}
                                                    autoComplete={'name'}
                                                    disabled={!canChangeName}
                                                    readOnly={
                                                        formState.isSubmitting
                                                    }
                                                />
                                            </FormControl>
                                            <FormMessage />
                                        </div>
                                    </FormItem>
                                )}
                            />

                            {/* Its own flow rather than a second field in this
                                form: the address a password reset goes to is
                                not something a live cookie alone may change,
                                so the endpoint behind it is gated on a
                                confirmed identity. */}
                            <div data-slot={'setting-row'} className={rowClass}>
                                <RowLabel
                                    note={
                                        canChangeEmail
                                            ? pendingEmail && (
                                                  <Trans>
                                                      Waiting for{' '}
                                                      <bdi>{pendingEmail}</bdi>{' '}
                                                      to be confirmed
                                                  </Trans>
                                              )
                                            : MANAGED_NOTE
                                    }
                                >
                                    <Trans>Email</Trans>
                                </RowLabel>
                                <div
                                    className={
                                        'flex min-w-0 items-center gap-3'
                                    }
                                >
                                    <span
                                        className={
                                            'text-muted-foreground truncate'
                                        }
                                    >
                                        {user?.email}
                                    </span>
                                    {canChangeEmail && (
                                        <EmailChangeDialog
                                            trigger={
                                                <Button
                                                    variant={'outline'}
                                                    size={'sm'}
                                                    type={'button'}
                                                    className={'shrink-0'}
                                                >
                                                    <Trans>Change</Trans>
                                                </Button>
                                            }
                                        />
                                    )}
                                </div>
                            </div>

                            <LanguageRow />
                        </CardContent>

                        {canChangeName && (
                            <CardFooter>
                                <FormButton disabled={!form.formState.isDirty}>
                                    <Trans>Save changes</Trans>
                                </FormButton>
                            </CardFooter>
                        )}
                    </form>
                </Form>
            </Card>

            <AvatarCropDialog
                file={cropping}
                busy={uploading}
                onCancel={() => setCropping(null)}
                onConfirm={(file, crop) =>
                    void upload({ file, crop }).catch(() => {})
                }
            />
        </>
    )
}

export default ProfileCard
