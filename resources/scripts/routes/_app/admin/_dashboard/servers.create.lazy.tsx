import {
    createServer,
    serverQueries,
    serverSchema,
} from '@/features/servers/admin/api.ts'
import CreateError from '@/features/servers/components/admin/Create/CreateError.tsx'
import CreatedServer, {
    type CreatedServerInfo,
    createdServer,
} from '@/features/servers/components/admin/Create/CreatedServer.tsx'
import {
    type ServerFormInput,
    type ServerFormValues,
    anotherServer,
    checkImageFits,
    clearServerDraft,
    createErrorMapping,
    peekServerDraft,
    serverErrors,
    serverFormDefaults,
    stepOfField,
    stepOfServerError,
    steps,
    toCreateValues,
} from '@/features/servers/components/admin/Create/form.ts'
import NetworkStep from '@/features/servers/components/admin/Create/steps/NetworkStep.tsx'
import OperatingSystemStep from '@/features/servers/components/admin/Create/steps/OperatingSystemStep.tsx'
import OwnerStep from '@/features/servers/components/admin/Create/steps/OwnerStep.tsx'
import ReviewStep from '@/features/servers/components/admin/Create/steps/ReviewStep.tsx'
import SizeStep from '@/features/servers/components/admin/Create/steps/SizeStep.tsx'
import StepFocus from '@/features/servers/components/admin/Create/steps/StepFocus.tsx'
import StepFooter from '@/features/servers/components/admin/Create/steps/StepFooter.tsx'
import StepList from '@/features/servers/components/admin/Create/steps/StepList.tsx'
import StepSlide from '@/features/servers/components/admin/Create/steps/StepSlide.tsx'
import { useStepSummary } from '@/features/servers/components/admin/Create/steps/use-step-summary.ts'
import useHostnameFromName from '@/features/servers/components/admin/Create/use-hostname-from-name.ts'
import SavePresetDialog from '@/features/servers/presets/components/SavePresetDialog.tsx'
import useUnsavedChanges from '@/hooks/use-unsaved-changes.ts'
import { getApiErrorMessage, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconArrowRight } from '@tabler/icons-react'
import { Link, createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { FormEvent, useEffect, useRef, useState } from 'react'
import { FieldPath, useForm } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Button, buttonVariants } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import {
    ResponsiveDialog,
    ResponsiveDialogContent,
} from '@/components/ui/ResponsiveDialog'
import { Heading } from '@/components/ui/Typography'

type Field = FieldPath<ServerFormInput>

const REVIEW = steps.length - 1
const FORM_ID = 'new-server'

/** The step list, with the summary it reads from inside the form. */
const CreateStepList = (
    props: Omit<Parameters<typeof StepList>[0], 'steps' | 'summary'>
) => <StepList steps={steps} summary={useStepSummary()} {...props} />

/*
 * The quick dialog leaves the storage and the bridge to the panel. Here they
 * are on screen, so they are asked for. Checked by hand after the schema:
 * a refinement would only run once every other field is valid.
 */
const placementFields: [Field, number][] = [
    ['storageId', 0],
    ['networkInterfaceId', 2],
]

/** The stepped New server page (NewServerSteps board). */
const CreateServerPage = () => {
    const { t } = useLingui()
    const navigate = useNavigate()
    const search = Route.useSearch()
    const [done, setDone] = useState<Set<number>>(() => new Set())
    const [created, setCreated] = useState<CreatedServerInfo | null>(null)
    const [isCreatedOpen, setIsCreatedOpen] = useState(false)
    // What the quick dialog held when "More options" was pressed.
    const [draft] = useState(peekServerDraft)

    const form = useForm<ServerFormInput, unknown, ServerFormValues>({
        resolver: zodResolver(serverSchema),
        defaultValues: { ...serverFormDefaults, ...draft },
    })

    // No further than the first step that hasn't passed its Continue: a
    // reload or a link opens the address with an empty form.
    const asked = steps.findIndex(({ id }) => id === search.step)
    const open = steps.findIndex((_, index) => !done.has(index))
    const step = Math.max(0, Math.min(asked, open === -1 ? REVIEW : open))

    useEffect(() => clearServerDraft(), [])
    useHostnameFromName(form)
    useUnsavedChanges(form.formState.isDirty || draft !== null)

    // A field Continue flagged is checked again as it changes, so its error
    // clears once it's answered. Steps aren't submits, so the form's own
    // re-validation never starts.
    useEffect(() => {
        const { unsubscribe } = form.watch((_, { name }) => {
            if (name && form.getFieldState(name as Field).error) {
                void form.trigger(name as Field)
            }
        })

        return unsubscribe
    }, [form])

    /** Flag an empty storage or bridge on `only` that step, or on all. */
    const missingPlacement = (only?: number) => {
        let first: number | null = null

        for (const [field, index] of placementFields) {
            if (only !== undefined && index !== only) continue
            if (form.getValues(field)) continue

            form.setError(field, { type: 'manual', message: t`Required` })
            first ??= index
        }

        return first
    }

    /** Validate one step's fields; true when it can be left. */
    const validate = async (index: number) => {
        const fields = steps[index]!.fields as Field[]
        if (fields.length === 0) return true

        const valid = await form.trigger(fields, { shouldFocus: true })
        const missing = missingPlacement(index)

        if (!valid || missing !== null) return false
        if (index === 3 && !checkImageFits(form.getValues(), form.setError)) {
            return false
        }

        return true
    }

    // When Review came up: a second click on Continue lands on Create
    // server, and that click shouldn't build a VM.
    const reviewShownAt = useRef(0)

    const goTo = (index: number) => {
        if (index === REVIEW) reviewShownAt.current = Date.now()
        form.clearErrors('root')
        if (index === step) return

        void navigate({
            to: '/admin/servers/create',
            search: { step: steps[index]!.id },
        })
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

    const submit = async (data: ServerFormValues) => {
        const missing = missingPlacement()
        if (missing !== null) return goTo(missing)
        if (!checkImageFits(form.getValues(), form.setError)) return goTo(3)

        try {
            setCreated(
                createdServer(await createServer(toCreateValues(data)), data)
            )
            setIsCreatedOpen(true)
            void queryClient.invalidateQueries({
                queryKey: serverQueries.all(),
            })
        } catch (e) {
            const keys = Object.keys(serverErrors(e))

            if (keys.length === 0) {
                // Refusals that aren't about a field, such as no VMID left in
                // the node's range, still say why.
                form.setError('root', {
                    type: 'server',
                    message: getApiErrorMessage(e, ''),
                })
                console.error(e)

                return
            }

            handleFormErrors(
                e,
                form.setError,
                createErrorMapping(e, data.disks)
            )
            goTo(Math.min(...keys.map(stepOfServerError)))
        }
    }

    const leave = () =>
        navigate({ to: '/admin/servers', replace: true, ignoreBlocker: true })

    const another = () => {
        form.reset(anotherServer(form.getValues()))
        setDone(new Set())
        setIsCreatedOpen(false)
        goTo(0)
    }

    // Back to the first step with a field the schema refused.
    const invalid = () => {
        const fields = Object.keys(form.formState.errors)
        if (fields.length > 0) goTo(Math.min(...fields.map(stepOfField)))
    }

    const onSubmit = (event: FormEvent<HTMLFormElement>) => {
        // A dialog's form portalled out of this one still bubbles here.
        if (event.target !== event.currentTarget) return

        // Continue, or Enter in a field, moves on.
        if (step !== REVIEW) {
            event.preventDefault()
            void advance()

            return
        }

        if (Date.now() - reviewShownAt.current < 500) {
            event.preventDefault()

            return
        }

        void form.handleSubmit(submit, invalid)(event)
    }

    return (
        <Form {...form}>
            <form id={FORM_ID} noValidate onSubmit={onSubmit}>
                <div
                    className={
                        'mx-auto flex w-full max-w-[920px] flex-col gap-5'
                    }
                >
                    <Heading>
                        <Trans>New server</Trans>
                    </Heading>
                    <div
                        className={
                            'grid grid-cols-1 items-start gap-5 @3xl:grid-cols-[220px_minmax(0,1fr)] @3xl:gap-8'
                        }
                    >
                        <CreateStepList
                            current={step}
                            done={done}
                            onSelect={select}
                        />
                        {/* A container, so the steps lay their fields out by
                            the width that's left beside the list. */}
                        <div
                            className={'@container flex min-w-0 flex-col gap-5'}
                        >
                            <StepSlide step={step}>
                                {step === 0 && <OwnerStep />}
                                {step === 1 && <SizeStep onEdit={goTo} />}
                                {step === 2 && <NetworkStep />}
                                {step === 3 && <OperatingSystemStep />}
                                {step === REVIEW && (
                                    <ReviewStep onEdit={goTo} />
                                )}
                            </StepSlide>
                            <StepFocus step={step} />

                            {form.formState.errors.root && (
                                <CreateError
                                    reason={form.formState.errors.root.message}
                                />
                            )}
                        </div>
                    </div>
                </div>
            </form>
            <StepFooter
                back={
                    step > 0 && (
                        <Button
                            type={'button'}
                            variant={'outline'}
                            onClick={() => goTo(step - 1)}
                        >
                            <Trans>Back</Trans>
                        </Button>
                    )
                }
                // On every step: a preset is a partial answer,
                // so it can be saved as soon as the build it
                // should repeat is filled in.
                extra={
                    <SavePresetDialog
                        trigger={
                            <Button type={'button'} variant={'ghost'}>
                                <Trans>Save as preset</Trans>
                            </Button>
                        }
                    />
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
                    <FormButton form={FORM_ID} pendingLabel={t`Creating`}>
                        <Trans>Create server</Trans>
                    </FormButton>
                ) : (
                    <Button type={'submit'} form={FORM_ID}>
                        <Trans>Continue</Trans>
                        <IconArrowRight className={'size-[15px]'} />
                    </Button>
                )}
            </StepFooter>
            <ResponsiveDialog
                open={isCreatedOpen}
                onOpenChange={open => {
                    if (!open) void leave()
                }}
            >
                <ResponsiveDialogContent>
                    {created && (
                        <CreatedServer
                            server={created}
                            onDone={leave}
                            onAnother={another}
                        />
                    )}
                </ResponsiveDialogContent>
            </ResponsiveDialog>
        </Form>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/servers/create'
)({
    component: CreateServerPage,
})
