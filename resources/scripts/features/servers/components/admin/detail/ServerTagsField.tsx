import { useBackupPolicies } from '@/features/backup-policies/api.ts'
import { useFirewallPolicies } from '@/features/firewall-policies/api.ts'
import { useServerTags } from '@/features/servers/admin/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'
import { Fragment } from 'react'
import { useWatch } from 'react-hook-form'

import { TagsForm } from '@/components/ui/Forms'

/**
 * A server's tags, with the running policies they bring under the field, so an
 * admin sees what a tag does before saving it.
 */
const ServerTagsField = () => {
    const { t } = useLingui()
    const tags = useWatch({ name: 'tags' }) as string[]
    const { data: suggestions } = useServerTags()
    const { data: firewall } = useFirewallPolicies()
    const { data: backups } = useBackupPolicies()

    const brought = [
        ...(firewall?.policies ?? []).map(policy => ({
            ...policy,
            to: '/admin/policies/firewall' as const,
        })),
        ...(backups ?? []).map(policy => ({
            ...policy,
            to: '/admin/policies/backups' as const,
        })),
    ].filter(
        policy =>
            policy.isEnabled &&
            policy.serverTags.length > 0 &&
            policy.serverTags.every(tag => tags.includes(tag))
    )

    return (
        <TagsForm
            name='tags'
            label={t`Tags`}
            placeholder='nomail'
            suggestions={suggestions?.map(({ tag }) => tag)}
            description={
                brought.length > 0 ? (
                    <>
                        <Trans>Policies:</Trans>{' '}
                        {brought.map((policy, i) => (
                            <Fragment key={policy.uuid}>
                                {i > 0 && ', '}
                                <Link
                                    to={policy.to}
                                    className='text-foreground underline underline-offset-4'
                                >
                                    {policy.name}
                                </Link>
                            </Fragment>
                        ))}
                    </>
                ) : undefined
            }
        />
    )
}

export default ServerTagsField
