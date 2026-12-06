import ImageIconDisplay from '@/features/images/components/ImageIconDisplay.tsx'
import { ImageIcon } from '@/types/image.ts'
import { IconStack2 } from '@tabler/icons-react'

import SelectForm, {
    SelectFormItem,
} from '@/components/ui/Forms/SelectForm.tsx'

/** Names whose capitals the snake-case value can't carry. */
const ICON_LABELS: Partial<Record<string, string>> = {
    almalinux: 'AlmaLinux',
    centos: 'CentOS',
}

export const formatIconLabel = (icon: string) =>
    ICON_LABELS[icon] ??
    icon
        .split('_')
        .map(s => s.charAt(0).toUpperCase() + s.slice(1))
        .join(' ')

const IconOption = ({
    icon,
    label,
}: {
    icon: ImageIcon | null
    label: string
}) => (
    <span className={'flex items-center gap-2'}>
        <ImageIconDisplay
            icon={icon}
            defaultIcon={IconStack2}
            className={
                'text-muted-foreground size-4 [&:not(.tabler-icon)]:fill-current'
            }
        />
        <span>{label}</span>
    </span>
)

/**
 * The group's mark. "None" is an item rather than a separate Clear control:
 * the schema reads its empty value as no icon.
 */
const ImageIconSelect = () => (
    <SelectForm
        name={'icon'}
        label={'Icon'}
        placeholder={'None'}
        items={[
            {
                value: '',
                label: <IconOption icon={null} label={'None'} />,
            },
            ...Object.values(ImageIcon).map(
                (icon): SelectFormItem => ({
                    value: icon,
                    label: (
                        <IconOption icon={icon} label={formatIconLabel(icon)} />
                    ),
                })
            ),
        ]}
    />
)

export default ImageIconSelect
