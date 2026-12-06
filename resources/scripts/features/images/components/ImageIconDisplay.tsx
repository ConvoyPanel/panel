import { ImageIcon } from '@/types/image.ts'
import { ElementType } from 'react'

import {
    AlmaLinuxLogo,
    AlpineLinuxLogo,
    ArchLinuxLogo,
    CentosLogo,
    DebianLogo,
    FedoraLogo,
    RockyLinuxLogo,
    UbuntuLogo,
    WindowsLogo,
} from '@/components/ui/Icons/OsLogos'

/**
 * Each OS's own logo in its own colours. They ignore `currentColor`, so a
 * mark reads the same in either theme and on any surface.
 */
export const ImageIconMap: Record<ImageIcon, ElementType> = {
    [ImageIcon.UBUNTU]: UbuntuLogo,
    [ImageIcon.DEBIAN]: DebianLogo,
    [ImageIcon.CENTOS]: CentosLogo,
    [ImageIcon.FEDORA]: FedoraLogo,
    [ImageIcon.WINDOWS]: WindowsLogo,
    [ImageIcon.ROCKY_LINUX]: RockyLinuxLogo,
    [ImageIcon.ALMALINUX]: AlmaLinuxLogo,
    [ImageIcon.ALPINE_LINUX]: AlpineLinuxLogo,
    [ImageIcon.ARCH_LINUX]: ArchLinuxLogo,
}

interface ImageIconDisplayProps {
    icon: ImageIcon | null
    className?: string
    defaultIcon?: ElementType
}

const ImageIconDisplay = ({
    icon,
    className,
    defaultIcon: DefaultIcon,
}: ImageIconDisplayProps) => {
    const IconComponent = icon ? ImageIconMap[icon] : undefined

    if (!IconComponent) {
        return DefaultIcon ? <DefaultIcon className={className} /> : null
    }

    return <IconComponent className={className} />
}

export default ImageIconDisplay
