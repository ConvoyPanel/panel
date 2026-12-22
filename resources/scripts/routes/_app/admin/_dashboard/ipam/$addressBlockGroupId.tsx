import {
    preloadAddressBlockGroup,
    useAddressBlockGroup,
} from '@/features/ipam/api.ts'
import useTitle from '@/hooks/use-title.ts'
import { processAxiosError, requireNumericIds } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import useCrumbTitle from '@/components/ui/Navigation/use-crumb-title.ts'

const BlockGroupLayout = () => {
    const { data: group } = useAddressBlockGroup()

    useTitle(group?.name)
    useCrumbTitle(group?.name)

    return <Outlet />
}

export const Route = createFileRoute(
    '/_app/admin/_dashboard/ipam/$addressBlockGroupId'
)({
    beforeLoad: ({ params }) => requireNumericIds(params.addressBlockGroupId),
    loader: ({ params: { addressBlockGroupId } }) =>
        preloadAddressBlockGroup(Number(addressBlockGroupId)).catch(
            processAxiosError
        ),
    component: BlockGroupLayout,
    staticData: {
        title: msg`Block group`,
    },
})
