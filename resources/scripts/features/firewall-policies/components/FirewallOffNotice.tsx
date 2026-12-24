import Can from '@/features/auth/components/Can.tsx'
import { isolate } from '@/utils/bidi.ts'
import { plural } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import { Button } from '@/components/ui/Button'
import { NoticeLine } from '@/components/ui/Notice'

import type { UnenforcedCluster } from '../api.ts'

/**
 * The datacenter firewall is off where a policy covers servers, so Proxmox
 * isn't applying it there. One cluster links to its node, where the firewall
 * is turned on; several link to the node list.
 */
const FirewallOffNotice = ({ clusters }: { clusters: UnenforcedCluster[] }) => {
    const { t } = useLingui()
    const [first] = clusters

    if (!first) return null

    const name = isolate(first.name)
    const servers = clusters.reduce((sum, c) => sum + c.serverCount, 0)

    const where =
        clusters.length === 1
            ? t`The Proxmox firewall is off in ${name}.`
            : plural(
                  { count: clusters.length },
                  {
                      one: 'The Proxmox firewall is off in # cluster.',
                      other: 'The Proxmox firewall is off in # clusters.',
                  }
              )
    const effect = plural(servers, {
        one: 'Until it’s on, policies don’t apply to # server.',
        other: 'Until it’s on, policies don’t apply to # servers.',
    })

    return (
        <NoticeLine
            action={
                <Can permission='nodes.manage'>
                    <Button variant='outline' size='sm' asChild>
                        {clusters.length === 1 ? (
                            <Link
                                to='/admin/nodes/$nodeId'
                                params={{ nodeId: String(first.nodeId) }}
                            >
                                {t`Review`}
                            </Link>
                        ) : (
                            <Link to='/admin/nodes'>{t`Review`}</Link>
                        )}
                    </Button>
                </Can>
            }
        >
            {where} {effect}
        </NoticeLine>
    )
}

export default FirewallOffNotice
