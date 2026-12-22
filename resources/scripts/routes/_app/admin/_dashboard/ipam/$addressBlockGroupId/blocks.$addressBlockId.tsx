import {
    preloadAddressBlock,
    useAddressBlock,
} from '@/features/ipam/blocks/api.ts'
import blockCidr from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import useTitle from '@/hooks/use-title.ts'
import { processAxiosError, requireNumericIds } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import useCrumbTitle from '@/components/ui/Navigation/use-crumb-title.ts'

const AddressBlockLayout = () => {
    const { data: block } = useAddressBlock()

    useTitle(block?.name ?? `${block?.baseIp}/${block?.prefixLengthFrom}`)
    // The page heading's name for it.
    useCrumbTitle(block ? blockCidr(block) : undefined)

    return <Outlet />
}

export const Route = createFileRoute(
    '/_app/admin/_dashboard/ipam/$addressBlockGroupId/blocks/$addressBlockId'
)({
    beforeLoad: ({ params }) => requireNumericIds(params.addressBlockId),
    loader: ({ params: { addressBlockGroupId, addressBlockId } }) =>
        preloadAddressBlock(
            Number(addressBlockGroupId),
            Number(addressBlockId)
        ).catch(processAxiosError),
    component: AddressBlockLayout,
    staticData: {
        title: msg`Block`,
    },
})
