import { useNodeTags, useNodes } from '@/features/nodes/api.ts'
import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import ImagePicker from '@/features/servers/components/admin/Create/pickers/ImagePicker.tsx'
import NetworkInterfacePicker from '@/features/servers/components/admin/Create/pickers/NetworkInterfacePicker.tsx'
import NodePicker from '@/features/servers/components/admin/Create/pickers/NodePicker.tsx'
import StoragePicker from '@/features/servers/components/admin/Create/pickers/StoragePicker.tsx'
import VlanPicker from '@/features/servers/components/admin/Create/pickers/VlanPicker.tsx'
import ServerTagsField from '@/features/servers/components/admin/detail/ServerTagsField.tsx'
import {
    type PresetEditorValues,
    createServerPreset,
    presetEditorSchema,
    serverPresetQueries,
    serverPresetSchema,
    updateServerPreset,
} from '@/features/servers/presets/api.ts'
import {
    presetFormValues,
    presetSettingsFromForm,
} from '@/features/servers/presets/form-mapping.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import useUnsavedChanges from '@/hooks/use-unsaved-changes.ts'
import type { ServerPreset } from '@/types/server-preset'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus, IconTrash } from '@tabler/icons-react'
import { Link, useNavigate } from '@tanstack/react-router'
import { useEffect, useRef } from 'react'
import {
    useFieldArray,
    useForm,
    useFormContext,
    useWatch,
} from 'react-hook-form'

import { Button, buttonVariants } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import {
    Form,
    FormButton,
    FormControl,
    FormField,
    FormItem,
} from '@/components/ui/Form'
import FormToolbar from '@/components/ui/FormToolbar'
import {
    CheckboxForm,
    InputForm,
    LimitField,
    TagsForm,
} from '@/components/ui/Forms'
import { toast } from '@/components/ui/Toast'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

/** The API's `settings.*` errors back onto the editor's fields. */
const errorMapping = (error: unknown): Record<string, string> => {
    const keys = Object.keys(
        (error as { response?: { data?: { errors?: object } } })?.response?.data
            ?.errors ?? {}
    )
    const camel = (key: string) =>
        key.replace(/_([a-z0-9])/g, (_, char: string) => char.toUpperCase())

    return Object.fromEntries(
        keys
            .filter(key => key.startsWith('settings.'))
            .map(key => {
                const field = key.slice('settings.'.length)

                return [
                    key,
                    field === 'image_group_uuid'
                        ? 'imageGroupId'
                        : camel(field),
                ]
            })
    )
}

const Placement = () => {
    const { t } = useLingui()
    const { setValue } = useFormContext<PresetEditorValues>()
    const [placement, nodeId, tags] = useWatch<
        PresetEditorValues,
        ['placement', 'nodeId', 'nodeTags']
    >({ name: ['placement', 'nodeId', 'nodeTags'] })
    const { data: suggestions } = useNodeTags()
    const { data: nodes } = useNodes({ perPage: 100 })

    const matching = nodes?.items.filter(node =>
        tags.every(tag => node.tags.includes(tag))
    ).length

    // Storage, bridge, VLAN and extra disks are ids on one node.
    const choose = (next: PresetEditorValues['placement']) => {
        setValue('placement', next, { shouldDirty: true })
        if (next === 'node') return

        setValue('nodeId', '')
        setValue('storageId', '')
        setValue('networkInterfaceId', '')
        setValue('vlanTag', '')
        setValue('disks', [])
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Placement</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex flex-col gap-4'}>
                <FormField
                    name={'placement'}
                    render={({ field }) => (
                        <FormItem>
                            {/* Scrolls on a phone too narrow for it, the way
                                a list's status filter does. */}
                            <div
                                className={
                                    'clip-slack no-scrollbar scroll-fade-x max-w-full overflow-x-auto'
                                }
                            >
                                <FormControl>
                                    <SegmentedControl<string>
                                        value={field.value}
                                        onValueChange={value =>
                                            choose(
                                                value as PresetEditorValues['placement']
                                            )
                                        }
                                        aria-label={t`Placement`}
                                        className={'w-fit max-w-none'}
                                    >
                                        <SegmentedControlItem value={'any'}>
                                            <Trans>Any node</Trans>
                                        </SegmentedControlItem>
                                        <SegmentedControlItem value={'tags'}>
                                            <Trans>Tagged nodes</Trans>
                                        </SegmentedControlItem>
                                        <SegmentedControlItem value={'node'}>
                                            <Trans>One node</Trans>
                                        </SegmentedControlItem>
                                    </SegmentedControl>
                                </FormControl>
                            </div>
                        </FormItem>
                    )}
                />
                {placement === 'tags' && (
                    <TagsForm
                        name={'nodeTags'}
                        label={t`Node tags`}
                        placeholder={'fra, nvme'}
                        suggestions={suggestions}
                        description={
                            tags.length > 0 && matching !== undefined
                                ? tags.length === 1
                                    ? plural(matching, {
                                          one: '# node has this tag',
                                          other: '# nodes have this tag',
                                      })
                                    : plural(matching, {
                                          one: '# node has all of these tags',
                                          other: '# nodes have all of these tags',
                                      })
                                : undefined
                        }
                    />
                )}
                {placement === 'node' && (
                    <div
                        className={
                            'grid grid-cols-1 items-start gap-4 @lg:grid-cols-2'
                        }
                    >
                        <NodePicker />
                        <StoragePicker
                            nodeId={nodeId ? Number(nodeId) : null}
                            requiredContentTypes={['storesKvm']}
                        />
                    </div>
                )}
            </CardContent>
        </Card>
    )
}

const Size = () => {
    const { t } = useLingui()
    const { control } = useFormContext<PresetEditorValues>()
    const [placement, nodeId] = useWatch<
        PresetEditorValues,
        ['placement', 'nodeId']
    >({ name: ['placement', 'nodeId'] })
    const { fields, append, remove } = useFieldArray({ control, name: 'disks' })

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Size</Trans>
                </CardTitle>
                {placement === 'node' && (
                    <CardAction>
                        <Button
                            type={'button'}
                            variant={'outline'}
                            size={'sm'}
                            disabled={!nodeId}
                            onClick={() =>
                                append({ storageId: '', size: '10' })
                            }
                        >
                            <IconPlus /> <Trans>Add disk</Trans>
                        </Button>
                    </CardAction>
                )}
            </CardHeader>
            <CardContent className={'flex flex-col gap-4'}>
                <div
                    className={
                        'grid grid-cols-1 items-start gap-4 @xl:grid-cols-3'
                    }
                >
                    <InputForm
                        name={'cpu'}
                        label={'vCPU'}
                        inputMode={'numeric'}
                    />
                    <InputForm
                        name={'memory'}
                        label={t`Memory`}
                        inputMode={'decimal'}
                        suffix={'GiB'}
                    />
                    <InputForm
                        name={'disk'}
                        label={t`Primary disk`}
                        inputMode={'decimal'}
                        suffix={'GiB'}
                    />
                </div>
                {fields.map((field, index) => {
                    const number = index + 2

                    return (
                        <div
                            key={field.id}
                            className={
                                'grid grid-cols-[minmax(0,1fr)_minmax(0,8.25rem)_auto] items-end gap-3'
                            }
                        >
                            <StoragePicker
                                nodeId={nodeId ? Number(nodeId) : null}
                                requiredContentTypes={['storesKvm']}
                                name={`disks.${index}.storageId`}
                                label={t`Disk ${number}`}
                            />
                            <InputForm
                                name={`disks.${index}.size`}
                                label={t`Size`}
                                inputMode={'decimal'}
                                suffix={'GiB'}
                            />
                            <Button
                                type={'button'}
                                variant={'ghost'}
                                size={'icon'}
                                className={'mb-px'}
                                onClick={() => remove(index)}
                                aria-label={t`Remove disk ${number}`}
                            >
                                <IconTrash className={'size-4'} />
                            </Button>
                        </div>
                    )
                })}
            </CardContent>
        </Card>
    )
}

const Limits = () => {
    const { t } = useLingui()

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Limits</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'flush'}>
                <LimitField
                    name={'bandwidth'}
                    label={t`Bandwidth`}
                    suffix={'GiB'}
                    offLabel={t`Unmetered`}
                    inputMode={'decimal'}
                />
                <LimitField
                    name={'speedLimit'}
                    label={t`Speed limit`}
                    suffix={'MB/s'}
                    offLabel={t`Uncapped`}
                    inputMode={'decimal'}
                />
                <LimitField
                    name={'backupCount'}
                    label={t`Backups`}
                    offLabel={t`Unlimited`}
                    inputMode={'numeric'}
                />
                <LimitField
                    name={'backupSize'}
                    label={t`Backup storage`}
                    suffix={'GiB'}
                    offLabel={t`Unlimited`}
                    inputMode={'decimal'}
                />
            </CardContent>
        </Card>
    )
}

const Network = () => {
    const { t } = useLingui()
    const [placement, nodeId, networkInterfaceId] = useWatch<
        PresetEditorValues,
        ['placement', 'nodeId', 'networkInterfaceId']
    >({ name: ['placement', 'nodeId', 'networkInterfaceId'] })
    const { data: interfaces } = useNetworkInterfaces(
        placement === 'node' && nodeId ? Number(nodeId) : null
    )
    const selected = interfaces?.find(
        item => item.id.toString() === networkInterfaceId
    )

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Network</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex flex-col gap-4'}>
                {placement === 'node' && (
                    <div
                        className={
                            'grid grid-cols-1 items-start gap-4 @lg:grid-cols-2'
                        }
                    >
                        <NetworkInterfacePicker
                            nodeId={nodeId ? Number(nodeId) : null}
                        />
                        <VlanPicker networkInterface={selected} />
                    </div>
                )}
                <div
                    className={
                        'grid grid-cols-1 items-start gap-4 @lg:grid-cols-2'
                    }
                >
                    <InputForm
                        name={'addressesIpv4Count'}
                        label={t`IPv4 addresses`}
                        inputMode={'numeric'}
                    />
                    <InputForm
                        name={'addressesIpv6Count'}
                        label={t`IPv6 addresses`}
                        inputMode={'numeric'}
                    />
                </div>
            </CardContent>
        </Card>
    )
}

/** The same choices, in the same order, as the New server form's step 4. */
const Install = () => {
    const { t } = useLingui()
    const { setValue } = useFormContext<PresetEditorValues>()
    const deferredOsSelection = useWatch<
        PresetEditorValues,
        'deferredOsSelection'
    >({ name: 'deferredOsSelection' })
    const wasDeferred = useRef(deferredOsSelection)

    useEffect(() => {
        if (wasDeferred.current === deferredOsSelection) return

        wasDeferred.current = deferredOsSelection
        setValue('shouldStartOnCompletion', !deferredOsSelection)
    }, [deferredOsSelection, setValue])

    const builds = !deferredOsSelection

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Install</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex flex-col gap-4'}>
                <div className={'flex flex-col gap-2'}>
                    <CheckboxForm
                        name={'deferredOsSelection'}
                        label={t`Let the owner choose the OS`}
                    />
                    {builds && (
                        <CheckboxForm
                            name={'shouldStartOnCompletion'}
                            label={t`Start once the install finishes`}
                        />
                    )}
                </div>
                {builds && <ImagePicker />}
            </CardContent>
        </Card>
    )
}

interface Props {
    /** The preset being changed; none for a new one. */
    preset?: ServerPreset
}

/** New preset and editing one: every setting the New server form can take from a preset. */
const PresetEditor = ({ preset }: Props) => {
    const { t } = useLingui()
    const navigate = useNavigate()
    const mutate = useQueryMutator<ServerPreset[]>(
        serverPresetQueries.list().queryKey
    )
    const form = useForm<PresetEditorValues>({
        resolver: zodResolver(presetEditorSchema) as never,
        defaultValues: presetFormValues(preset ?? null),
    })

    useEffect(() => {
        form.reset(presetFormValues(preset ?? null))
    }, [form, preset])
    useUnsavedChanges(form.formState.isDirty)

    const submit = async (values: PresetEditorValues) => {
        const builds = !values.deferredOsSelection
        const settings = presetSettingsFromForm({
            ...values,
            // An image only means something to a build.
            imageGroupId: builds ? values.imageGroupId : '',
            imageUuid: builds ? values.imageUuid : '',
        })
        const details = serverPresetSchema.parse({
            name: values.name,
            description: values.description,
        })

        try {
            const saved = preset
                ? await updateServerPreset(preset.uuid, details, settings)
                : await createServerPreset(details, settings)

            await mutate(
                presets =>
                    preset
                        ? (presets ?? []).map(item =>
                              item.uuid === saved.uuid ? saved : item
                          )
                        : [...(presets ?? []), saved],
                false
            )
            toast.add({
                title: preset ? t`Preset saved` : t`Preset created`,
                type: 'success',
            })
            navigate({ to: '/admin/server-presets', ignoreBlocker: true })
        } catch (e) {
            if (!handleFormErrors(e, form.setError, errorMapping(e))) {
                toast.add({ title: t`Couldn't save the preset`, type: 'error' })
            }
        }
    }

    return (
        <Form {...form}>
            <form noValidate onSubmit={form.handleSubmit(submit)}>
                <div className={'mx-auto w-full max-w-4xl'}>
                    <FormToolbar
                        title={preset ? preset.name : t`New preset`}
                        actions={
                            <>
                                <Link
                                    to={'/admin/server-presets'}
                                    className={buttonVariants({
                                        variant: 'ghost',
                                    })}
                                >
                                    <Trans>Cancel</Trans>
                                </Link>
                                <FormButton>
                                    {preset
                                        ? t`Save changes`
                                        : t`Create preset`}
                                </FormButton>
                            </>
                        }
                    />
                    <div className={'flex flex-col gap-4 pt-5'}>
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Preset</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent
                                className={
                                    'grid grid-cols-1 items-start gap-4 @lg:grid-cols-2'
                                }
                            >
                                <InputForm name={'name'} label={t`Name`} />
                                <InputForm
                                    name={'description'}
                                    label={t`Description`}
                                />
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Server</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <ServerTagsField />
                            </CardContent>
                        </Card>
                        <Placement />
                        <Size />
                        <Limits />
                        <Network />
                        <Install />
                    </div>
                </div>
            </form>
        </Form>
    )
}

export default PresetEditor
