import { AddressBlock } from '@/types/address-block.ts'

/** A block's CIDR: what an operator recognises it by, ahead of any name it was given. */
const blockCidr = (block: Pick<AddressBlock, 'baseIp' | 'prefixLengthFrom'>) =>
    `${block.baseIp}/${block.prefixLengthFrom}`

/**
 * The block's name, or its description when it has none. Empty when it only
 * repeats the CIDR, which is already shown beside it.
 */
export const blockLabel = (
    block: Pick<
        AddressBlock,
        'baseIp' | 'prefixLengthFrom' | 'name' | 'description'
    >
) => {
    const label = block.name || block.description || ''

    return label === blockCidr(block) ? '' : label
}

export default blockCidr
