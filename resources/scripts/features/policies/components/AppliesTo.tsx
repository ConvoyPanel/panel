import { useLingui } from '@lingui/react/macro'
import { IconHexagon, IconServer } from '@tabler/icons-react'

import TagList from '@/components/ui/TagList.tsx'

import { type PolicyTargetKind, targetKind } from '../target.ts'

interface Props {
    policy: Parameters<typeof targetKind>[0]
}

/** A policy row's Applies to cell: all nodes, or the tags of its nodes or servers. */
const AppliesTo = ({ policy }: Props) => {
    const { t } = useLingui()
    const kind = targetKind(policy)
    const Icon = kind === 'servers' ? IconServer : IconHexagon
    const labels: Record<PolicyTargetKind, string> = {
        all: t`All nodes`,
        nodes: t`Tagged nodes`,
        servers: t`Tagged servers`,
    }

    return (
        <span
            className='text-foreground flex items-center gap-2 whitespace-nowrap'
            title={labels[kind]}
        >
            <Icon
                className='text-muted-foreground size-4 shrink-0'
                stroke={1.75}
                aria-hidden
            />
            {kind === 'all' ? (
                labels.all
            ) : (
                <>
                    <span className='sr-only'>{labels[kind]}</span>
                    <TagList
                        tags={
                            kind === 'servers'
                                ? policy.serverTags
                                : policy.nodeTags
                        }
                        to={
                            kind === 'servers'
                                ? '/admin/servers'
                                : '/admin/nodes'
                        }
                    />
                </>
            )}
        </span>
    )
}

export default AppliesTo
