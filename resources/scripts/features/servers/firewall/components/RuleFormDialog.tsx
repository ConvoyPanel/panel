import {
    CUSTOM_MACRO,
    type FirewallRule,
    type RuleDirection,
    type RuleFormValues,
    createRule,
    datacenterRefs,
    describeRuleIntent,
    firewallQueries,
    ruleFormDefaults,
    ruleFormSchema,
    ruleToFormValues,
    updateRule,
    useFirewallMacros,
    useFirewallRefs,
} from '@/features/servers/firewall/api.ts'
import ServiceField from '@/features/servers/firewall/components/ServiceField.tsx'
import SourceField from '@/features/servers/firewall/components/SourceField.tsx'
import {
    getApiErrorMessage,
    handleFormErrors,
    hasFieldErrorsOutside,
} from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { type ReactElement, useEffect, useId, useMemo } from 'react'
import { useForm, useWatch } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@/components/ui/Collapsible'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import {
    InputForm,
    SelectForm,
    type SelectFormItem,
    SwitchForm,
} from '@/components/ui/Forms'
import TabForm from '@/components/ui/Forms/TabForm.tsx'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'
import { Separator } from '@/components/ui/Separator'
import { TabsTrigger } from '@/components/ui/Tabs'
import { toast } from '@/components/ui/Toast'

const ICMP_PROTOCOLS = ['icmp', 'icmpv6', 'ipv6-icmp']

const LISTED_PROTOCOLS = ['tcp', 'udp', 'icmp']

/** The protocol list's last choice, which shows a field to type one in. */
const OTHER = 'other'

interface Props {
    uuid: string
    /** The rule being edited. Absent means this dialog creates one. */
    rule?: FirewallRule
    /**
     * Which chain a new rule starts in, so "Add rule" opens in the chain it was
     * pressed from. Still editable under Advanced. Ignored when editing.
     */
    defaultDirection?: RuleDirection
    /** Where a new rule lands. Ignored when editing. */
    position?: number
    open: boolean
    onOpenChange: (open: boolean) => void
    trigger?: ReactElement
}

const RuleFormDialog = ({
    uuid,
    rule,
    defaultDirection = 'in',
    position,
    open,
    onOpenChange,
    trigger,
}: Props) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const isEditing = rule !== undefined

    const { data: macros } = useFirewallMacros(uuid)
    const { data: refs } = useFirewallRefs(uuid)

    const initialValues = (): RuleFormValues =>
        rule
            ? ruleToFormValues(rule)
            : { ...ruleFormDefaults, direction: defaultDirection }

    const form = useForm<RuleFormValues>({
        resolver: zodResolver(ruleFormSchema),
        defaultValues: initialValues(),
    })

    // A dialog kept mounted between openings would otherwise show the previous
    // rule's values, or a stale copy of this one after someone else edited it.
    useEffect(() => {
        if (open) form.reset(initialValues())
    }, [open, rule, defaultDirection])

    const values = useWatch({ control: form.control }) as RuleFormValues

    const isCustom = values.macro === CUSTOM_MACRO
    const isIcmp = ICMP_PROTOCOLS.includes(
        (values.protocol ?? '').trim().toLowerCase()
    )
    const isOutbound = values.direction === 'out'
    const protocolId = useId()

    const protocol = (values.protocol ?? '').trim().toLowerCase()
    const protocolChoice = LISTED_PROTOCOLS.includes(protocol)
        ? protocol
        : OTHER

    // A field that no longer shows doesn't keep what it had: the rule would be
    // refused for it, or match less than the form says.
    const pickService = (macro: string) => {
        form.setValue('protocol', macro === CUSTOM_MACRO ? 'tcp' : '')
        form.setValue('destinationPort', '')
        form.setValue('icmpType', '')
        form.clearErrors(['protocol', 'destinationPort', 'icmpType'])
    }
    const pickProtocol = (choice: string | null) => {
        form.setValue('protocol', !choice || choice === OTHER ? '' : choice)
        if (choice === 'icmp') form.setValue('destinationPort', '')
        else form.setValue('icmpType', '')
        form.clearErrors(['protocol', 'destinationPort', 'icmpType'])
    }

    const protocolItems: SelectFormItem[] = [
        { value: 'tcp', label: 'TCP' },
        { value: 'udp', label: 'UDP' },
        { value: 'icmp', label: 'ICMP' },
        { value: OTHER, label: t`Other` },
    ]

    // Only the levels a rule realistically needs. The nine syslog severities are
    // a Proxmox implementation detail; a rule either records its matches or it
    // does not, and an operator who wants `debug` has the Proxmox UI.
    const logLevelItems: SelectFormItem[] = [
        { value: '', label: t`Don't log` },
        { value: 'info', label: t`Log matches` },
    ]

    // Only the datacenter-scoped ones; see `datacenterRefs`.
    const groups = useMemo(() => datacenterRefs(refs), [refs])

    // FormButton derives its own pending state from the form's isSubmitting,
    // which handleSubmit already holds open for the duration of this promise.
    const { mutateAsync: submit } = useMutation({
        mutationFn: (submitted: RuleFormValues) =>
            isEditing
                ? updateRule(uuid, rule.position!, submitted)
                : createRule(uuid, submitted, position),
        onSuccess: () => {
            // Positions renumber on any write, so the whole list is refetched
            // rather than patched.
            queryClient.invalidateQueries({
                queryKey: firewallQueries.all(uuid),
            })
            toast.add({
                title: isEditing ? t`Rule updated` : t`Rule added`,
                type: 'success',
            })
            onOpenChange(false)
        },
    })

    const onSubmit = async (submitted: RuleFormValues) => {
        try {
            await submit(submitted)
        } catch (e) {
            // Advanced can be folded away, so a refusal there keeps the toast.
            const shown = [
                'action',
                'macro',
                'comment',
                isOutbound ? 'destination_address' : 'source_address',
                ...(isCustom
                    ? ['protocol', isIcmp ? 'icmp_type' : 'destination_port']
                    : []),
            ]
            if (
                !handleFormErrors(e, form.setError) ||
                hasFieldErrorsOutside(e, shown)
            ) {
                toast.add({
                    title: getApiErrorMessage(
                        e,
                        isEditing
                            ? t`Couldn't update the rule`
                            : t`Couldn't add the rule`
                    ),
                    type: 'error',
                })
            }
        }
    }

    const inboundTitle = isEditing ? t`Edit inbound rule` : t`New inbound rule`
    const outboundTitle = isEditing
        ? t`Edit outbound rule`
        : t`New outbound rule`

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            {trigger && <ResponsiveDialogTrigger render={trigger} />}
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {isOutbound ? outboundTitle : inboundTitle}
                    </ResponsiveDialogTitle>
                    {/* The description is the preview. It used to be a static
                        sentence that read the same however the form was filled
                        in; saying the rule back is the one thing the form could
                        not do, and it needs no furniture of its own to do it. */}
                    <ResponsiveDialogDescription>
                        {describeRuleIntent(values)}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(onSubmit)}>
                        {/* Capped at every width, not just `max-sm:`.
                            DialogContent is `fixed -translate-y-1/2`, so an
                            uncapped body grew the popup past the viewport and
                            centered it off-screen -- title above the top edge,
                            submit button below the bottom one. */}
                        <ResponsiveDialogBody>
                            {/* The scroll lives on this wrapper, not on the
                                body, so the body keeps its own responsive
                                padding.

                                `-m-1 p-1` is not spacing -- it nets to zero.
                                Scrolling one axis forces the other to clip
                                (CSS has no overflow-y:auto/overflow-x:visible),
                                so a focused field's 3px ring was being sliced
                                off at the left and right edges of the scroll
                                box. The inset gives the ring somewhere to go
                                while the fields stay aligned with the header
                                and footer. */}
                            <div
                                className={
                                    '-m-1 max-h-[60vh] overflow-y-auto p-1'
                                }
                            >
                                <FieldGroup>
                                    <TabForm
                                        name={'action'}
                                        label={t`Action`}
                                        // Shown only for the option it explains.
                                        // Permanently on screen it was the second
                                        // thing read, for a choice made once.
                                        description={
                                            values.action === 'REJECT'
                                                ? t`Sends a refusal back, so the sender fails immediately. Drop stays silent and lets it time out.`
                                                : undefined
                                        }
                                        tabsListProps={{
                                            className:
                                                'grid w-full grid-cols-3',
                                        }}
                                    >
                                        {/* Named as Proxmox names them, and as the
                                        rules table renders them. */}
                                        <TabsTrigger value={'ACCEPT'}>
                                            <Trans>Accept</Trans>
                                        </TabsTrigger>
                                        <TabsTrigger value={'DROP'}>
                                            <Trans>Drop</Trans>
                                        </TabsTrigger>
                                        <TabsTrigger value={'REJECT'}>
                                            <Trans>Reject</Trans>
                                        </TabsTrigger>
                                    </TabForm>

                                    <ServiceField
                                        macros={macros ?? []}
                                        onPick={pickService}
                                    />

                                    {/* A macro already carries these, and the API
                                    rejects a rule that sets both. */}
                                    {isCustom && (
                                        <div
                                            className={'grid grid-cols-2 gap-3'}
                                        >
                                            <Field>
                                                <FieldLabel
                                                    htmlFor={protocolId}
                                                >
                                                    <Trans>Protocol</Trans>
                                                </FieldLabel>
                                                <Select
                                                    items={protocolItems}
                                                    modal={false}
                                                    value={protocolChoice}
                                                    onValueChange={pickProtocol}
                                                >
                                                    <SelectTrigger
                                                        id={protocolId}
                                                        className={'w-full'}
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {protocolItems.map(
                                                            item => (
                                                                <SelectItem
                                                                    key={
                                                                        item.value
                                                                    }
                                                                    value={
                                                                        item.value
                                                                    }
                                                                >
                                                                    {item.label}
                                                                </SelectItem>
                                                            )
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </Field>
                                            {/* Proxmox refuses a port on ICMP,
                                                and a type on anything else. */}
                                            {isIcmp ? (
                                                <InputForm
                                                    name={'icmpType'}
                                                    label={t`ICMP type`}
                                                    description={t`Such as echo-request. Leave blank for any.`}
                                                />
                                            ) : (
                                                <InputForm
                                                    name={'destinationPort'}
                                                    label={t`Port`}
                                                    description={t`Such as 443 or 80:85. Leave blank for any.`}
                                                />
                                            )}
                                            {protocolChoice === OTHER && (
                                                <InputForm
                                                    name={'protocol'}
                                                    label={t`Protocol name`}
                                                    description={t`As Proxmox knows it, such as sctp or gre.`}
                                                />
                                            )}
                                        </div>
                                    )}

                                    {/* The far end of the connection, which is the
                                    one the chain does not already state. */}
                                    {isOutbound ? (
                                        <SourceField
                                            name={'destinationAddress'}
                                            label={t`Destination`}
                                            groups={groups}
                                        />
                                    ) : (
                                        <SourceField
                                            name={'sourceAddress'}
                                            label={t`Source`}
                                            groups={groups}
                                        />
                                    )}

                                    <InputForm
                                        name={'comment'}
                                        label={t`Comment`}
                                        placeholder={t`What is this rule for?`}
                                    />

                                    {isEditing && (
                                        <SwitchForm
                                            name={'enabled'}
                                            label={t`Rule is on`}
                                            description={t`Turn off to keep the rule without enforcing it.`}
                                        />
                                    )}

                                    <Separator />

                                    <Collapsible>
                                        <CollapsibleTrigger>
                                            <Trans>Advanced</Trans>
                                        </CollapsibleTrigger>
                                        {/* The panel is `overflow-hidden` so it
                                            can animate its height, which also
                                            clips the 3px focus ring off every
                                            field inside it. `-m-1 p-1` nets to
                                            zero -- the fields stay where they
                                            were -- while moving the clip edge
                                            4px out so the ring has somewhere to
                                            draw. `pt-3` rather than `pt-4`
                                            because the padding now supplies the
                                            other 4px. */}
                                        <CollapsiblePanel
                                            className={'-m-1 p-1'}
                                        >
                                            <FieldGroup className={'pt-3'}>
                                                {/* Here rather than at the top of
                                                the form: the chain the Add rule
                                                button was pressed in already
                                                answered this. */}
                                                <TabForm
                                                    name={'direction'}
                                                    label={t`Direction`}
                                                    tabsListProps={{
                                                        className:
                                                            'grid w-full grid-cols-2',
                                                    }}
                                                >
                                                    <TabsTrigger value={'in'}>
                                                        <Trans>Inbound</Trans>
                                                    </TabsTrigger>
                                                    <TabsTrigger value={'out'}>
                                                        <Trans>Outbound</Trans>
                                                    </TabsTrigger>
                                                </TabForm>

                                                {isOutbound ? (
                                                    <InputForm
                                                        name={'sourceAddress'}
                                                        label={t`Source`}
                                                        placeholder={t`Any`}
                                                    />
                                                ) : (
                                                    <InputForm
                                                        name={
                                                            'destinationAddress'
                                                        }
                                                        label={t`Destination`}
                                                        placeholder={t`Any`}
                                                    />
                                                )}

                                                <InputForm
                                                    name={'sourcePort'}
                                                    label={t`Source port`}
                                                    placeholder={t`Any`}
                                                />
                                                <InputForm
                                                    name={'interface'}
                                                    label={t`Network interface`}
                                                    placeholder={t`All interfaces`}
                                                    description={t`Restrict to one device, e.g. net0.`}
                                                />
                                                <SelectForm
                                                    name={'logLevel'}
                                                    label={t`Logging`}
                                                    items={logLevelItems}
                                                />
                                            </FieldGroup>
                                        </CollapsiblePanel>
                                    </Collapsible>
                                </FieldGroup>
                            </div>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                {isEditing ? t`Save rule` : t`Add rule`}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default RuleFormDialog
