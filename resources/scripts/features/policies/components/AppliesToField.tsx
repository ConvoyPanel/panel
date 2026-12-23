import { useNodeTags, useNodes } from '@/features/nodes/api.ts'
import { serverQueries, useServerTags } from '@/features/servers/admin/api.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { useWatch } from 'react-hook-form'

import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
} from '@/components/ui/Form'
import { TagsForm } from '@/components/ui/Forms'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

import type { PolicyTargetKind } from '../target.ts'

const describeNodes = (count: number, tags: number) => {
    if (tags === 1) {
        return count === 0
            ? t`No node has this tag`
            : plural(count, {
                  one: '# node has this tag',
                  other: '# nodes have this tag',
              })
    }

    return count === 0
        ? t`No node has all of these tags`
        : plural(count, {
              one: '# node has all of these tags',
              other: '# nodes have all of these tags',
          })
}

const describeServers = (count: number, tags: number) => {
    if (tags === 1) {
        return count === 0
            ? t`No server has this tag`
            : plural(count, {
                  one: '# server has this tag',
                  other: '# servers have this tag',
              })
    }

    return count === 0
        ? t`No server has all of these tags`
        : plural(count, {
              one: '# server has all of these tags',
              other: '# servers have all of these tags',
          })
}

const NodeTagsField = () => {
    const tags = useWatch({ name: 'nodeTags' }) as string[]
    const { data: suggestions } = useNodeTags()
    const { data: nodes } = useNodes({ perPage: 100 })

    const count = nodes?.items.filter(node =>
        tags.every(tag => node.tags.includes(tag))
    ).length

    return (
        <TagsForm
            name='nodeTags'
            placeholder='fra, nvme'
            suggestions={suggestions}
            description={
                tags.length > 0 && count !== undefined
                    ? describeNodes(count, tags.length)
                    : undefined
            }
        />
    )
}

const ServerTagsField = () => {
    const tags = useWatch({ name: 'serverTags' }) as string[]
    const { data: suggestions } = useServerTags()
    // Only the total is used. The list can be longer than a page, so the API
    // counts them.
    const { data: servers } = useQuery({
        ...serverQueries.list({ page: 1, perPage: 1, filters: { tags } }),
        enabled: tags.length > 0,
    })

    return (
        <TagsForm
            name='serverTags'
            placeholder='nomail'
            suggestions={suggestions?.map(({ tag }) => tag)}
            description={
                tags.length > 0 && servers
                    ? describeServers(servers.pagination.total, tags.length)
                    : undefined
            }
        />
    )
}

/**
 * The Applies to field of a policy dialog, for a form with `targetShape`: all
 * nodes, or the nodes or servers with every tag typed under it.
 */
const AppliesToField = () => {
    const { t } = useLingui()
    const target = useWatch({ name: 'target' }) as PolicyTargetKind

    return (
        <>
            <FormField
                name='target'
                render={({ field }) => (
                    <FormItem>
                        <FormLabel>
                            <Trans>Applies to</Trans>
                        </FormLabel>
                        <FormControl>
                            <SegmentedControl
                                size='lg'
                                value={field.value}
                                onValueChange={field.onChange}
                                aria-label={t`Applies to`}
                                className='flex w-full'
                            >
                                <SegmentedControlItem
                                    value='all'
                                    className='flex-1'
                                >
                                    <Trans>All nodes</Trans>
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value='nodes'
                                    className='flex-1'
                                >
                                    <Trans>Tagged nodes</Trans>
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value='servers'
                                    className='flex-1'
                                >
                                    <Trans>Tagged servers</Trans>
                                </SegmentedControlItem>
                            </SegmentedControl>
                        </FormControl>
                    </FormItem>
                )}
            />
            {target !== 'all' && (
                <div className='-mt-2'>
                    {target === 'nodes' ? (
                        <NodeTagsField />
                    ) : (
                        <ServerTagsField />
                    )}
                </div>
            )}
        </>
    )
}

export default AppliesToField
