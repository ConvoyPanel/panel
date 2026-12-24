import { ConnectionErrorType } from '@/types/node.ts'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg } from '@lingui/core/macro'

interface ConnectionErrorCopy {
    /** What went wrong, in the admin's terms rather than cURL's. */
    title: string
    /** Why it happened and what to do about it, ideally on this very screen. */
    description: string
}

/**
 * The API already classifies failures (see `App\Enums\Node\
 * ConnectionErrorCode`), so the UI's job is to turn that classification into
 * something actionable. Each message names the control that fixes it where one
 * exists; the raw cURL text stays available behind the details disclosure for
 * the cases where it genuinely helps.
 *
 * Every Proxmox call goes to the node's agent on port 2115, which forwards it
 * to the node's own API. The network errors are about reaching the agent; the
 * token errors are about the token the agent holds.
 *
 * Shared by the create screen's connection test and the node overview, which is
 * why it lives at the feature root: both turn the same `ConnectionErrorCode`
 * into the same sentence, and a node whose certificate is untrusted should read
 * identically whether you meet it while adding the node or a month later.
 */
const CONNECTION_ERROR_COPY: Record<
    ConnectionErrorType,
    Record<keyof ConnectionErrorCopy, MessageDescriptor>
> = {
    [ConnectionErrorType.TlsError]: {
        title: msg`Couldn't verify the TLS certificate`,
        description: msg`Convoy reached Anchor on the node but could not verify its certificate. It takes the one the node’s Proxmox cluster signed, or a public one for exactly this address. If the cluster’s CA changed, run the enrollment command again, from Anchor in the node’s settings. On a trusted private network, you can switch off “Verify TLS certificate” instead.`,
    },
    [ConnectionErrorType.CertificateExpired]: {
        title: msg`The node’s certificate expired`,
        description: msg`Renew it on the node with pvecm updatecerts --force, then restart pveproxy (systemctl restart pveproxy).`,
    },
    [ConnectionErrorType.ConnectionRefused]: {
        title: msg`The node refused the connection`,
        description: msg`Nothing answered on port 2115. Check that Anchor is running on the node (systemctl status anchor) and that the node’s firewall allows port 2115 from Convoy.`,
    },
    [ConnectionErrorType.NoIpv6]: {
        title: msg`This panel has no IPv6 connection`,
        description: msg`The node’s address is an IPv6 address, which Convoy can’t reach. Turn on IPv6 for Docker on the panel’s host, or use an IPv4 address or name for the node.`,
    },
    [ConnectionErrorType.Timeout]: {
        title: msg`The host did not respond in time`,
        description: msg`Convoy could not get a reply before giving up. The host may be powered off or unreachable from this network, or a firewall may be silently dropping the traffic rather than refusing it.`,
    },
    [ConnectionErrorType.DnsError]: {
        title: msg`That address doesn't resolve`,
        description: msg`Convoy could not look up the node’s address, so it never reached the node. Check it for typos, and make sure the name resolves from wherever Convoy runs. An internal-only name will not resolve from outside your network. If the name worked before and the panel’s machine has just restarted, run convoy restart there.`,
    },
    [ConnectionErrorType.TokenInvalid]: {
        title: msg`Proxmox rejected Anchor’s API token`,
        description: msg`Anchor reached the Proxmox API, but Proxmox doesn’t recognize its token. Run the enrollment command on the node again, from Anchor in the node’s settings. It creates a new token.`,
    },
    [ConnectionErrorType.AnchorTokenRejected]: {
        title: msg`Proxmox no longer accepts Anchor’s API token`,
        description: msg`Anchor reached the Proxmox API, but Proxmox refused its token with a 401. Joining a cluster does this, because the cluster’s API tokens replace the node’s own. Run the enrollment command on the node again, from Anchor in the node’s settings. It creates a new token.`,
    },
    [ConnectionErrorType.TokenMissingPermissions]: {
        title: msg`Anchor’s API token lacks permissions`,
        description: msg`Proxmox will not let the token Anchor holds manage this node. Run the enrollment command on the node again, from Anchor in the node’s settings. It creates a new token with the permissions Convoy needs.`,
    },
    [ConnectionErrorType.AgentUnavailable]: {
        title: msg`Anchor can’t carry Convoy’s calls`,
        description: msg`Convoy reaches the node’s Proxmox API only through Anchor. Install or update Anchor on the node, then run the enrollment command there. It’s under Anchor in the node’s settings.`,
    },
    [ConnectionErrorType.ClockSkew]: {
        title: msg`The node’s clock is wrong`,
        description: msg`Anchor takes a call only when its clock and Convoy’s agree within a few minutes. Set the time on the node, for example with systemctl restart chrony, and check the panel’s host too.`,
    },
    [ConnectionErrorType.ProxmoxUnreachable]: {
        title: msg`Proxmox isn’t answering on the node`,
        description: msg`Anchor is running, but the Proxmox API did not answer it. Check pveproxy and pvedaemon on the node (systemctl status pveproxy pvedaemon). A storage that hangs can keep pvedaemon busy.`,
    },
    [ConnectionErrorType.Other]: {
        title: msg`Convoy could not connect to this host`,
        description: msg`The connection failed for a reason Convoy does not recognize. The details have the error as it came.`,
    },
}

export const connectionErrorCopy = (
    code: ConnectionErrorType | null
): ConnectionErrorCopy => {
    const copy =
        CONNECTION_ERROR_COPY[code ?? ConnectionErrorType.Other] ??
        CONNECTION_ERROR_COPY[ConnectionErrorType.Other]

    return {
        title: i18n._(copy.title),
        description: i18n._(copy.description),
    }
}
