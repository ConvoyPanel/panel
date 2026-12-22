import { isolate } from '@/utils/bidi.ts'
import { plural } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'

import type { UnenforcedCluster } from '../api.ts'

/**
 * The datacenter firewall is off where a policy covers servers, so Proxmox
 * isn't applying it there. One cluster links to its node, where the firewall
 * is turned on; several link to the node list.
 */
const FirewallOffBanner = ({ clusters }: { clusters: UnenforcedCluster[] }) => {
    const { t } = useLingui()
    const [first] = clusters

    if (!first) return null

    const name = isolate(first.name)
    const servers = clusters.reduce((sum, c) => sum + c.serverCount, 0)

    return (
        <Alert variant='warning'>
            <AlertTitle>
                {clusters.length === 1
                    ? t`Firewall off in ${name}`
                    : plural(
                          { count: clusters.length },
                          {
                              one: 'Firewall off in # cluster',
                              other: 'Firewall off in # clusters',
                          }
                      )}
            </AlertTitle>
            <AlertDescription>
                {plural(servers, {
                    one: 'Policies don’t apply to # server until the Proxmox firewall is on.',
                    other: 'Policies don’t apply to # servers until the Proxmox firewall is on.',
                })}
            </AlertDescription>
            <AlertAction>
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
            </AlertAction>
        </Alert>
    )
}

export default FirewallOffBanner
