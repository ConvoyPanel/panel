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
        description: msg`Convoy reached Anchor on the node but could not verify its certificate, which is the node’s Proxmox certificate. Run the enrollment command from this page on the node again if the cluster’s CA changed. On a trusted private network, you can switch off “Verify TLS certificate” instead.`,
    },
    [ConnectionErrorType.ConnectionRefused]: {
        title: msg`The node refused the connection`,
        description: msg`Nothing answered on port 2115. Check that Anchor is running on the node (systemctl status anchor) and that the node’s firewall allows port 2115 from Convoy.`,
    },
    [ConnectionErrorType.Timeout]: {
        title: msg`The host did not respond in time`,
        description: msg`Convoy could not get a reply before giving up. The host may be powered off or unreachable from this network, or a firewall may be silently dropping the traffic rather than refusing it.`,
    },
    [ConnectionErrorType.DnsError]: {
        title: msg`That address doesn't resolve`,
        description: msg`Convoy could not look up the node’s address, so it never reached the node. Check it for typos, and make sure the name resolves from wherever Convoy runs. An internal-only name will not resolve from outside your network.`,
    },
    [ConnectionErrorType.TokenInvalid]: {
        title: msg`Proxmox rejected Anchor’s API token`,
        description: msg`Anchor reached the Proxmox API, but Proxmox doesn’t recognise its token. Run the enrollment command from this page on the node again. It creates a new token.`,
    },
    [ConnectionErrorType.AnchorTokenRejected]: {
        title: msg`Proxmox no longer accepts Anchor’s API token`,
        description: msg`Anchor reached the Proxmox API, but Proxmox refused its token with a 401. Joining a cluster does this, because the cluster’s API tokens replace the node’s own. Run the enrollment command from this page on the node again. It creates a new token.`,
    },
    [ConnectionErrorType.TokenMissingPermissions]: {
        title: msg`Anchor’s API token lacks permissions`,
        description: msg`Proxmox will not let the token Anchor holds manage this node. Run the enrollment command from this page on the node again. It creates a new token with the permissions Convoy needs.`,
    },
    [ConnectionErrorType.AgentUnavailable]: {
        title: msg`Anchor can’t carry Convoy’s calls`,
        description: msg`Convoy reaches the node’s Proxmox API only through Anchor. Install or update Anchor on the node, then run the enrollment command from this page there.`,
    },
    [ConnectionErrorType.ProxmoxUnreachable]: {
        title: msg`Anchor couldn’t reach Proxmox`,
        description: msg`Anchor is running, but the Proxmox API on the node did not answer it. Check pveproxy on the node (systemctl status pveproxy).`,
    },
    [ConnectionErrorType.Other]: {
        title: msg`Convoy could not connect to this host`,
        description: msg`The connection failed for a reason Convoy does not recognise. The technical details below are the raw error from the host.`,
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
