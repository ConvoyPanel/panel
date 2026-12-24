import { nodeChangeQueries } from '@/features/node-changes/api.ts'
import { serverQueries } from '@/features/servers/admin/api.ts'
import { serverErrors } from '@/features/servers/components/admin/Create/form.ts'
import StepFocus from '@/features/servers/components/admin/Create/steps/StepFocus.tsx'
import StepFooter from '@/features/servers/components/admin/Create/steps/StepFooter.tsx'
import StepList from '@/features/servers/components/admin/Create/steps/StepList.tsx'
import useHostnameFromName from '@/features/servers/components/admin/Create/use-hostname-from-name.ts'
import {
    type ImportableGuest,
    importGuest,
    importQueries,
    useImportPreview,
    useImportableGuests,
} from '@/features/servers/import/api.ts'
import DetailsStep from '@/features/servers/import/components/DetailsStep.tsx'
import GuestStep, {
    guestKey,
    guestName,
} from '@/features/servers/import/components/GuestStep.tsx'
import NetworkStep from '@/features/servers/import/components/NetworkStep.tsx'
import ReviewStep from '@/features/servers/import/components/ReviewStep.tsx'
import {
    DETAILS,
    type Decisions,
    GUEST,
    type ImportFormInput,
    type ImportFormValues,
    NETWORK,
    REVIEW,
    detailsErrorMapping,
    importFormDefaults,
    importSchema,
    importSteps,
    isNetworkSettled,
    landsIn,
    nameFromGuest,
    noDecisions,
    toImportPayload,
} from '@/features/servers/import/form.ts'
import { useUser } from '@/features/users/api.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorCode } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconArrowRight } from '@tabler/icons-react'
import { Link, createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { FormEvent, useEffect, useRef, useState } from 'react'
import { FieldPath, useForm, useWatch } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Button, buttonVariants } from '@/components/ui/Button'
import { Form } from '@/components/ui/Form'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

type Field = FieldPath<ImportFormInput>

const addressCount = (count: number) =>
    count === 0
        ? t`no addresses`
        : plural(count, { one: '# address', other: '# addresses' })

/** The step list, with what each step settled read from inside the form. */
const ImportStepList = ({
    guest,
    networkSummary,
    ...props
}: Omit<Parameters<typeof StepList>[0], 'steps' | 'summary'> & {
    guest: ImportableGuest | null
    networkSummary: string | null
}) => {
    const userId = useWatch({ name: 'userId' })
    const { data: owner } = useUser(userId ? Number(userId) : null)

    return (
        <StepList
            steps={importSteps}
            summary={{
                guest: guest ? guestName(guest) : null,
                details: owner?.name ?? null,
                network: networkSummary,
                review: null,
            }}
            {...props}
        />
    )
}

/** The Import server page (ImportGuest to ImportReview boards). */
const ImportServerPage = () => {
    const navigate = useNavigate()
    const { guest: asked } = Route.useSearch()
    const [step, setStep] = useState(GUEST)
    const [done, setDone] = useState<Set<number>>(() => new Set())
    const [guest, setGuest] = useState<ImportableGuest | null>(null)
    const [decisions, setDecisions] = useState<Decisions>(noDecisions)
    const [networkError, setNetworkError] = useState<string | null>(null)
    // Which Review button was pressed, so only that one says Importing.
    const [addingAnother, setAddingAnother] = useState(false)

    const previewQuery = useImportPreview(
        guest?.nodeId ?? null,
        guest?.vmid ?? null
    )
    const preview = previewQuery.data
    const importable = preview !== undefined && preview.blockReason === null
    const settled =
        importable &&
        preview !== undefined &&
        isNetworkSettled(preview, decisions)

    const form = useForm<ImportFormInput, unknown, ImportFormValues>({
        resolver: zodResolver(importSchema),
        defaultValues: importFormDefaults,
    })

    useHostnameFromName(form)

    // A field Continue flagged is checked again as it changes, so its error
    // clears once it's answered.
    useEffect(() => {
        const { unsubscribe } = form.watch((_, { name }) => {
            if (name && form.getFieldState(name as Field).error) {
                void form.trigger(name as Field)
            }
        })

        return unsubscribe
    }, [form])

    const pick = (next: ImportableGuest) => {
        setGuest(next)
        // What was settled belonged to the last guest.
        setDecisions(noDecisions)
        setNetworkError(null)
        setDone(new Set())
        form.setValue('tags', [])
        form.setValue('name', nameFromGuest(next.name, next.vmid))
    }

    // Opened for one VM. Only the first time it's there: after that the list
    // is for picking another.
    const { data: guestList } = useImportableGuests()
    const hasPickedAsked = useRef(false)
    useEffect(() => {
        const found = guestList?.guests.find(
            item => guestKey(item) === asked && item.blockReason === null
        )
        if (!found || hasPickedAsked.current) return

        hasPickedAsked.current = true
        pick(found)
    }, [asked, guestList])

    /** Whether a step can be left going forward. */
    const canLeave = (index: number) =>
        index === GUEST ? importable : index === NETWORK ? settled : true

    const validate = async (index: number) => {
        if (!canLeave(index)) return false
        if (index !== DETAILS) return true

        return form.trigger(importSteps[DETAILS].fields as Field[], {
            shouldFocus: true,
        })
    }

    // When Review came up: a second click on Continue lands on Import
    // server, and that click shouldn't import anything.
    const reviewShownAt = useRef(0)

    const goTo = (index: number) => {
        if (index === REVIEW) reviewShownAt.current = Date.now()
        setStep(index)
        window.scrollTo({ top: 0 })
    }

    const advance = async () => {
        if (!(await validate(step))) return

        setDone(previous => new Set(previous).add(step))
        goTo(step + 1)
    }

    /** Back freely; forward only through steps that validate. */
    const select = async (index: number) => {
        if (index <= step) return goTo(index)

        for (let i = step; i < index; i++) {
            if (!(await validate(i))) return goTo(i)

            setDone(previous => new Set(previous).add(i))
        }

        goTo(index)
    }

    /**
     * Back to the Guest step for the next import. The limits stay, since a
     * batch tends to share a plan; the owner doesn't, since it tends not to.
     */
    const startOver = () => {
        const { bandwidth, speedLimit, backupCount, backupSize } =
            form.getValues()
        form.reset({
            ...importFormDefaults,
            bandwidth,
            speedLimit,
            backupCount,
            backupSize,
        })
        setGuest(null)
        setDecisions(noDecisions)
        setNetworkError(null)
        setDone(new Set())
        goTo(GUEST)
    }

    /** Whether the guest was imported. */
    const submit = async (
        values: ImportFormValues,
        another: boolean
    ): Promise<boolean> => {
        if (!guest || !preview) return false

        try {
            const id = await importGuest(
                guest.nodeId,
                guest.vmid,
                toImportPayload(values, preview, decisions)
            )
            const name = isolate(values.name)
            toast.add({
                title: t`Imported ${name}`,
                type: 'success',
            })
            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: serverQueries.lists(),
                }),
                queryClient.invalidateQueries({
                    queryKey: importQueries.all(),
                }),
                queryClient.invalidateQueries({
                    queryKey: nodeChangeQueries.all(),
                }),
            ])

            if (!another && asked) {
                navigate({ to: '/admin/servers/compare', replace: true })
            } else if (!another) {
                navigate({
                    to: '/admin/servers/$serverId',
                    params: { serverId: String(id) },
                    replace: true,
                })
            }

            return true
        } catch (e) {
            const code = getApiErrorCode(e)

            if (code === 'import_stale') {
                toast.add({
                    title: t`The guest changed since it was read. Check it again.`,
                    type: 'error',
                })
                await previewQuery.refetch()
                goTo(NETWORK)

                return false
            }

            if (code === 'import_refused') {
                toast.add({
                    title: t`This guest can't be imported right now`,
                    type: 'error',
                })
                await previewQuery.refetch()
                goTo(GUEST)

                return false
            }

            const errors = serverErrors(e)
            const keys = Object.keys(errors)

            if (keys.length === 0) {
                toast.add({
                    title: t`Couldn't import the server`,
                    type: 'error',
                })
                console.error(e)

                return false
            }

            const detailKeys = keys.filter(key => key in detailsErrorMapping)
            for (const key of detailKeys) {
                form.setError(detailsErrorMapping[key]!, {
                    type: 'manual',
                    message: errors[key]?.[0],
                })
            }

            const others = keys.filter(key => !(key in detailsErrorMapping))
            if (others.length > 0) {
                setNetworkError(
                    others.flatMap(key => errors[key] ?? []).join(' ')
                )
                void previewQuery.refetch()
            }

            goTo(detailKeys.length > 0 ? DETAILS : NETWORK)

            return false
        }
    }

    // Back to Details when the schema refused one of its fields.
    const invalid = () => goTo(DETAILS)

    const onSubmit = async (event: FormEvent<HTMLFormElement>) => {
        // A dialog's form portalled out of this one still bubbles here.
        if (event.target !== event.currentTarget) return

        if (step !== REVIEW) {
            event.preventDefault()
            void advance()

            return
        }

        if (Date.now() - reviewShownAt.current < 500) {
            event.preventDefault()

            return
        }

        const another =
            (event.nativeEvent as SubmitEvent).submitter?.dataset.another ===
            'true'
        setAddingAnother(another)

        let imported = false
        await form.handleSubmit(async values => {
            imported = await submit(values, another)
        }, invalid)(event)

        // After handleSubmit, so the reset isn't undone by its own bookkeeping.
        if (imported && another) startOver()
    }

    const { isSubmitting } = form.formState

    const kept = preview
        ? preview.addresses.filter(
              address => landsIn(address, decisions) !== null
          ).length
        : 0

    return (
        <Form {...form}>
            <form noValidate onSubmit={event => void onSubmit(event)}>
                <div
                    className={
                        'mx-auto flex w-full max-w-[920px] flex-col gap-5'
                    }
                >
                    <Heading>
                        <Trans>Import server</Trans>
                    </Heading>
                    <div
                        className={
                            'grid grid-cols-1 items-start gap-5 @3xl:grid-cols-[220px_minmax(0,1fr)] @3xl:gap-8'
                        }
                    >
                        <ImportStepList
                            guest={guest}
                            networkSummary={
                                settled && done.has(NETWORK)
                                    ? `${preview!.bridge ?? t`No network`} · ${addressCount(kept)}`
                                    : null
                            }
                            current={step}
                            done={done}
                            onSelect={select}
                        />
                        {/* A container, so the steps lay their fields out by
                            the width that's left beside the list. */}
                        <div
                            className={'@container flex min-w-0 flex-col gap-5'}
                        >
                            {step === GUEST && (
                                <GuestStep
                                    selected={guest ? guestKey(guest) : null}
                                    onSelect={pick}
                                    preview={preview}
                                    previewError={previewQuery.error}
                                    onRetryPreview={() =>
                                        previewQuery.refetch()
                                    }
                                />
                            )}
                            {step === DETAILS && preview && (
                                <DetailsStep preview={preview} />
                            )}
                            {step === NETWORK && preview && (
                                <NetworkStep
                                    preview={preview}
                                    decisions={decisions}
                                    onChange={next => {
                                        setDecisions(next)
                                        setNetworkError(null)
                                    }}
                                    refresh={() => previewQuery.refetch()}
                                    error={networkError}
                                />
                            )}
                            {step === REVIEW && preview && (
                                <ReviewStep
                                    preview={preview}
                                    decisions={decisions}
                                    onEdit={goTo}
                                />
                            )}
                            <StepFocus step={step} />

                            <StepFooter
                                back={
                                    step > GUEST && (
                                        <Button
                                            type={'button'}
                                            variant={'outline'}
                                            onClick={() => goTo(step - 1)}
                                        >
                                            <Trans>Back</Trans>
                                        </Button>
                                    )
                                }
                                cancel={
                                    <Link
                                        to={'/admin/servers'}
                                        className={buttonVariants({
                                            variant: 'ghost',
                                        })}
                                    >
                                        <Trans>Cancel</Trans>
                                    </Link>
                                }
                            >
                                {step === REVIEW ? (
                                    <>
                                        <Button
                                            type={'submit'}
                                            variant={'outline'}
                                            data-another={'true'}
                                            disabled={isSubmitting}
                                            loading={
                                                isSubmitting && addingAnother
                                            }
                                            pendingLabel={t`Importing`}
                                        >
                                            <Trans>
                                                Import and add another
                                            </Trans>
                                        </Button>
                                        <Button
                                            type={'submit'}
                                            disabled={isSubmitting}
                                            loading={
                                                isSubmitting && !addingAnother
                                            }
                                            pendingLabel={t`Importing`}
                                        >
                                            <Trans>Import server</Trans>
                                        </Button>
                                    </>
                                ) : (
                                    <Button
                                        type={'submit'}
                                        disabled={!canLeave(step)}
                                        loading={
                                            step === GUEST &&
                                            guest !== null &&
                                            previewQuery.isFetching
                                        }
                                    >
                                        <Trans>Continue</Trans>
                                        <IconArrowRight
                                            className={'size-[15px]'}
                                        />
                                    </Button>
                                )}
                            </StepFooter>
                        </div>
                    </div>
                </div>
            </form>
        </Form>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/servers/import'
)({
    component: ImportServerPage,
})
