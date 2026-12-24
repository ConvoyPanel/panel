import {
    createServer,
    serverQueries,
    serverSchema,
} from '@/features/servers/admin/api.ts'
import {
    type ServerFormInput,
    type ServerFormValues,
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
import StepList from '@/features/servers/components/admin/Create/steps/StepList.tsx'
import { useStepSummary } from '@/features/servers/components/admin/Create/steps/use-step-summary.ts'
import useHostnameFromName from '@/features/servers/components/admin/Create/use-hostname-from-name.ts'
import SavePresetDialog from '@/features/servers/presets/components/SavePresetDialog.tsx'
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
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

type Field = FieldPath<ServerFormInput>

const REVIEW = steps.length - 1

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
    const [step, setStep] = useState(0)
    const [done, setDone] = useState<Set<number>>(() => new Set())

    const form = useForm<ServerFormInput, unknown, ServerFormValues>({
        resolver: zodResolver(serverSchema),
        // What the quick dialog held when "More options" was pressed.
        defaultValues: { ...serverFormDefaults, ...peekServerDraft() },
    })

    useEffect(() => clearServerDraft(), [])
    useHostnameFromName(form)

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

    const submit = async (data: ServerFormValues) => {
        const missing = missingPlacement()
        if (missing !== null) return goTo(missing)
        if (!checkImageFits(form.getValues(), form.setError)) return goTo(3)

        try {
            await createServer(toCreateValues(data))
            toast.add({ title: t`Server created`, type: 'success' })
            await queryClient.invalidateQueries({
                queryKey: serverQueries.lists(),
            })
            navigate({ to: '/admin/servers', replace: true })
        } catch (e) {
            const keys = Object.keys(serverErrors(e))

            if (keys.length === 0) {
                // Refusals that aren't about a field, such as no VMID left in
                // the node's range, still say why.
                const reason = getApiErrorMessage(e, '')
                toast.add({
                    title: t`Couldn't create the server`,
                    description: reason || undefined,
                    type: 'error',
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
            <form noValidate onSubmit={onSubmit}>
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
                            'grid grid-cols-1 items-start gap-5 md:grid-cols-[220px_minmax(0,1fr)] md:gap-8'
                        }
                    >
                        <CreateStepList
                            current={step}
                            done={done}
                            onSelect={select}
                        />
                        <div className={'flex min-w-0 flex-col gap-5'}>
                            {step === 0 && <OwnerStep />}
                            {step === 1 && <SizeStep onEdit={goTo} />}
                            {step === 2 && <NetworkStep />}
                            {step === 3 && <OperatingSystemStep />}
                            {step === REVIEW && <ReviewStep onEdit={goTo} />}
                            <StepFocus step={step} />

                            <div
                                className={
                                    'flex items-center justify-between gap-2'
                                }
                            >
                                <div className={'flex gap-2'}>
                                    {step > 0 && (
                                        <Button
                                            type={'button'}
                                            variant={'outline'}
                                            onClick={() => goTo(step - 1)}
                                        >
                                            <Trans>Back</Trans>
                                        </Button>
                                    )}
                                    {/* On every step: a preset is a partial
                                        answer, so it can be saved as soon as
                                        the build it should repeat is filled in. */}
                                    <SavePresetDialog
                                        trigger={
                                            <Button
                                                type={'button'}
                                                variant={'ghost'}
                                            >
                                                <Trans>Save as preset</Trans>
                                            </Button>
                                        }
                                    />
                                </div>
                                <div className={'flex gap-2'}>
                                    <Link
                                        to={'/admin/servers'}
                                        className={buttonVariants({
                                            variant: 'ghost',
                                        })}
                                    >
                                        <Trans>Cancel</Trans>
                                    </Link>
                                    {step === REVIEW ? (
                                        <FormButton pendingLabel={t`Creating`}>
                                            <Trans>Create server</Trans>
                                        </FormButton>
                                    ) : (
                                        <Button type={'submit'}>
                                            <Trans>Continue</Trans>
                                            <IconArrowRight
                                                className={'size-[15px]'}
                                            />
                                        </Button>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </Form>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/servers/create'
)({
    component: CreateServerPage,
})
