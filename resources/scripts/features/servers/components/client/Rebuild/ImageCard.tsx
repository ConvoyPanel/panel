import { ImageDefinition } from '@/types/image.ts'
import { useLingui } from '@lingui/react/macro'
import byteSize from 'byte-size'

import {
    Field,
    FieldContent,
    FieldDescription,
    FieldLabel,
    FieldTitle,
} from '@/components/ui/Field'
import { RadioGroupItem } from '@/components/ui/RadioGroup'

interface Props {
    image: ImageDefinition
    /** The server's disk, in bytes. */
    disk: number
}

const size = (bytes: number) => byteSize(bytes, { units: 'iec' }).toString()

/**
 * The version half of the picker; same radio card as ImageGroupCard. Proxmox
 * can only grow an image's disk, so one that is larger than the server's can't
 * be installed. An older build can be smaller, so the smallest one counts.
 */
const ImageCard = ({ image, disk }: Props) => {
    const { t } = useLingui()
    const id = `image-${image.uuid}`
    const builds = image.versions?.length
        ? image.versions
        : image.latestVersion
          ? [image.latestVersion]
          : []
    const minimum = Math.min(...builds.map(build => build.minimumDisk))
    const isTooBig = builds.length > 0 && minimum > disk
    const needed = size(minimum)
    const available = size(disk)

    return (
        <FieldLabel htmlFor={id}>
            <Field orientation={'horizontal'} data-disabled={isTooBig}>
                <RadioGroupItem
                    id={id}
                    value={image.uuid}
                    disabled={isTooBig}
                />
                <FieldContent>
                    <FieldTitle>{image.name}</FieldTitle>
                    {isTooBig ? (
                        <FieldDescription>
                            {t`Needs a ${needed} disk. This server has ${available}.`}
                        </FieldDescription>
                    ) : (
                        image.description && (
                            <FieldDescription>
                                {image.description}
                            </FieldDescription>
                        )
                    )}
                </FieldContent>
            </Field>
        </FieldLabel>
    )
}

export default ImageCard
