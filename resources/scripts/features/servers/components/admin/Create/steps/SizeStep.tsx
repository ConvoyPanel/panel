import PresetPicker from '@/features/servers/presets/components/PresetPicker.tsx'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus, IconTrash } from '@tabler/icons-react'
import { useFieldArray, useFormContext, useWatch } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { InputForm, LimitField } from '@/components/ui/Forms'

import NodeTagsNotice from '../NodeTagsNotice'
import StoragePicker from '../pickers/StoragePicker'

/** Extra data disks, each on a storage of the node, sized in GiB. */
const AdditionalDisks = ({
    fields,
    remove,
}: {
    fields: { id: string }[]
    remove: (index: number) => void
}) => {
    const { t } = useLingui()
    const nodeId = useWatch({ name: 'nodeId' })

    return fields.map((field, index) => {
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
    })
}

/** Step 2: the build, from a preset or by hand, and its limits. */
const SizeStep = ({ onEdit }: { onEdit: (step: number) => void }) => {
    const { t } = useLingui()
    const { control } = useFormContext()
    const nodeId = useWatch({ name: 'nodeId' })
    const { fields, append, remove } = useFieldArray({ control, name: 'disks' })

    return (
        <>
            <NodeTagsNotice onChangeNode={() => onEdit(0)} />
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Size</Trans>
                    </CardTitle>
                    <CardAction>
                        <Button
                            type={'button'}
                            variant={'outline'}
                            size={'sm'}
                            disabled={!nodeId}
                            onClick={() => append({ storageId: '', size: 10 })}
                        >
                            <IconPlus />
                            <Trans>Add disk</Trans>
                        </Button>
                    </CardAction>
                </CardHeader>
                <CardContent className={'flex flex-col gap-4'}>
                    <PresetPicker />
                    <div
                        className={
                            'grid grid-cols-1 items-start gap-4 @lg:grid-cols-3'
                        }
                    >
                        <InputForm
                            name={'cpu'}
                            label={t`vCPU`}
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
                    <AdditionalDisks fields={fields} remove={remove} />
                </CardContent>
            </Card>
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
        </>
    )
}

export default SizeStep
