import {
    type CreateBackupPayload,
    createBackup,
    createBackupDefaults,
    createBackupSchema,
} from '@/features/servers/backups/api.ts'
import type { PaginatedBackups } from '@/features/servers/types.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import { Mutator } from '@/types/query.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { AxiosError } from 'axios'
import { format } from 'date-fns'
import { type ReactElement, useState } from 'react'
import { useForm } from 'react-hook-form'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@/components/ui/Collapsible'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm, SelectForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

// Mode decides what happens to a running server, so each label says so:
// "Kill" stops the VM for the duration of the backup.
const modeItems = [
    { value: 'snapshot', label: msg`Snapshot (no downtime)` },
    { value: 'suspend', label: msg`Suspend (pauses the server)` },
    { value: 'kill', label: msg`Kill (stops the server)` },
]

const compressionItems = [
    { value: 'zstd', label: msg`ZSTD (fast, recommended)` },
    { value: 'gzip', label: msg`GZIP (slower, smaller)` },
    { value: 'lzo', label: msg`LZO (fastest, larger)` },
    { value: 'none', label: msg`None` },
]

// The backend's backup failures are curated and actionable — the throttle names
// its window, and a node with no backup-capable storage says so. handleFormErrors
// only maps 422 field errors, so surface the message for everything else rather
// than burying it under a generic toast.
const errorMessage = (e: unknown, fallback: string): string =>
    e instanceof AxiosError && e.response?.data?.message
        ? e.response.data.message
        : fallback

interface Props {
    serverUuid: string
    mutate: Mutator<PaginatedBackups>
    trigger?: ReactElement
    /**
     * Why the quota forbids another backup. Set, the trigger goes inert and
     * says so on hover rather than opening a form the API will refuse — the
     * refusal is a 400, which handleFormErrors cannot map onto a field, so it
     * only ever surfaced as a toast after the user had filled the form in.
     */
    blockedReason?: string
}

const CreateBackupModal = ({
    serverUuid,
    mutate,
    trigger,
    blockedReason,
}: Props) => {
    const { t, i18n } = useLingui()
    const [open, setOpen] = useState(false)

    const form = useForm<CreateBackupPayload>({
        resolver: zodResolver(createBackupSchema),
        defaultValues: createBackupDefaults,
    })

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: CreateBackupPayload) => {
        try {
            const backup = await createBackup(serverUuid, data)

            await mutate(current => {
                if (!current) return

                return {
                    ...current,
                    items: [backup, ...current.items],
                    // A new backup counts against the quota immediately.
                    backupCount: current.backupCount + 1,
                }
            }, false)

            afterClose(() => form.reset(createBackupDefaults))
            setOpen(false)
            toast.add({ title: t`Backup started`, type: 'success' })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: errorMessage(e, t`Couldn’t create the backup.`),
                    type: 'error',
                })
            }
        }
    }

    // Only swap the trigger out while the dialog is closed. A scheduled backup
    // or a second tab can take the last slot mid-form, and yanking the dialog
    // shut under the user loses everything they typed — that case falls through
    // to the alert and the disabled submit below.
    if (blockedReason && !open) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    {/* aria-disabled rather than disabled: a disabled button
                        receives no pointer events, so the tooltip explaining
                        why it is disabled would never open. */}
                    <Button
                        aria-disabled
                        className={
                            'aria-disabled:cursor-not-allowed aria-disabled:opacity-50'
                        }
                        onClick={event => event.preventDefault()}
                    >
                        <IconPlus className={'size-4'} />
                        <Trans>Create backup</Trans>
                    </Button>
                </TooltipTrigger>
                <TooltipContent>{blockedReason}</TooltipContent>
            </Tooltip>
        )
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={next => {
                // A name to keep or replace, so that one press makes a backup.
                if (next && !form.formState.isDirty) {
                    const createdAt = format(new Date(), 'PP p')
                    form.reset({
                        ...createBackupDefaults,
                        name: t`Backup ${createdAt}`.slice(0, 40),
                    })
                }
                setOpen(next)
            }}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger
                render={
                    (trigger as ReactElement) ?? (
                        <Button>
                            <IconPlus className={'size-4'} />
                            <Trans>Create backup</Trans>
                        </Button>
                    )
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Create backup</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className={'space-y-4'}>
                            {blockedReason && (
                                <Alert variant={'destructive'}>
                                    <AlertDescription>
                                        {blockedReason}
                                    </AlertDescription>
                                </Alert>
                            )}
                            {/* A field called "name" reads as a person's name to
                                password managers, so 1Password offers to fill in
                                the account holder's. autoComplete alone does not
                                stop it — the vendor opt-outs do. */}
                            <InputForm
                                name={'name'}
                                label={t`Name`}
                                autoComplete={'off'}
                                data-1p-ignore
                                data-lpignore={'true'}
                                data-bwignore
                                data-form-type={'other'}
                            />
                            {/* Defaults (snapshot + zstd) cover the common case;
                                the rest stays out of the way until asked for. */}
                            <Collapsible>
                                <CollapsibleTrigger>
                                    <Trans>Advanced</Trans>
                                </CollapsibleTrigger>
                                <CollapsiblePanel>
                                    <div className={'space-y-4 pt-3'}>
                                        <SelectForm
                                            name={'mode'}
                                            label={t`Mode`}
                                            items={modeItems.map(
                                                ({ value, label }) => ({
                                                    value,
                                                    label: i18n._(label),
                                                })
                                            )}
                                        />
                                        <SelectForm
                                            name={'compressionType'}
                                            label={t`Compression`}
                                            items={compressionItems.map(
                                                ({ value, label }) => ({
                                                    value,
                                                    label: i18n._(label),
                                                })
                                            )}
                                        />
                                        <CheckboxForm
                                            name={'isLocked'}
                                            label={t`Lock this backup`}
                                            description={t`Automatic cleanup won’t delete it.`}
                                        />
                                    </div>
                                </CollapsiblePanel>
                            </Collapsible>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton disabled={Boolean(blockedReason)}>
                                <Trans>Create backup</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateBackupModal
