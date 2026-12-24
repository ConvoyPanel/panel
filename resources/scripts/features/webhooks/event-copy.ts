/**
 * What the event picker says about each event. An event of the audit log uses
 * the audit log's own sentence.
 */
import { auditEventSentence } from '@/features/audit/event-copy.ts'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'

type WebhookEvent = App.Enums.Webhook.WebhookEvent

const COMMON_EVENT_COPY: Record<WebhookEvent, MessageDescriptor> = {
    'server.created': msg`A server was created`,
    'server.ready': msg`An install or rebuild finished`,
    'server.install_failed': msg`An install or rebuild failed`,
    'server.reinstall_canceled': msg`A rebuild was canceled`,
    'server.updated': msg`A server's settings or limits changed`,
    'server.addresses_changed': msg`A move changed a server's addresses or ports`,
    'server.suspended': msg`A server was suspended`,
    'server.unsuspended': msg`A server was unsuspended`,
    'server.moved': msg`A server moved to another node`,
    'server.move_failed': msg`A server couldn't be moved`,
    'server.deleted': msg`A server was deleted`,
    'server.delete_failed': msg`A server couldn't be deleted`,
    'bandwidth.warning': msg`A server used 80% of its bandwidth`,
    'bandwidth.exceeded': msg`A server used all of its bandwidth`,
    'bandwidth.reset': msg`A server's month ended, with what it used`,
    'backup.completed': msg`A backup finished`,
    'backup.failed': msg`A backup failed`,
    'backup.restored': msg`A backup was restored`,
    'backup.restore_failed': msg`A backup couldn't be restored`,
    'node.unreachable': msg`A node stopped answering`,
    'node.recovered': msg`A node answers again`,
}

/** The names background work had before the common events. */
const FORMER_EVENT_COPY: Record<string, MessageDescriptor | undefined> = {
    'server.installation.completed': msg`An install or rebuild finished`,
    'server.installation.failed': msg`An install or rebuild failed`,
    'server.migration.completed': msg`A server moved to another node`,
    'server.migration.failed': msg`A server couldn't be moved`,
    'server.backup.completed': msg`A backup finished`,
    'server.backup.failed': msg`A backup failed`,
}

/** The headings of the common events, by the first part of their names. */
export const COMMON_EVENT_GROUPS: {
    prefix: string
    label: MessageDescriptor
}[] = [
    { prefix: 'server', label: msg`Servers` },
    { prefix: 'bandwidth', label: msg`Bandwidth` },
    { prefix: 'backup', label: msg`Backups` },
    { prefix: 'node', label: msg`Nodes` },
]

export const isCommonEvent = (event: string): event is WebhookEvent =>
    event in COMMON_EVENT_COPY

/** What an event is about in a sentence, or null for one this panel has none for. */
export const webhookEventSentence = (event: string): string | null => {
    const copy = isCommonEvent(event)
        ? COMMON_EVENT_COPY[event]
        : FORMER_EVENT_COPY[event]

    return copy ? i18n._(copy) : auditEventSentence(event, t`Someone`)
}
