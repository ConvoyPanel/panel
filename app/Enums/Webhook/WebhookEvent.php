<?php

namespace App\Enums\Webhook;

use App\Support\Webhooks\WebhookEvents;

/**
 * The events an integration usually wants, named after what happened rather than
 * who did it. Each carries the server and its owner with their external IDs.
 *
 * The names are part of the API: add cases, but don't rename or remove one. The
 * audit log's events can be subscribed to as well, see {@see WebhookEvents}.
 */
enum WebhookEvent: string
{
    case SERVER_CREATED = 'server.created';
    case SERVER_READY = 'server.ready';
    case SERVER_INSTALL_FAILED = 'server.install_failed';
    case SERVER_REINSTALL_CANCELED = 'server.reinstall_canceled';
    case SERVER_UPDATED = 'server.updated';
    case SERVER_ADDRESSES_CHANGED = 'server.addresses_changed';
    case SERVER_SUSPENDED = 'server.suspended';
    case SERVER_UNSUSPENDED = 'server.unsuspended';
    case SERVER_MOVED = 'server.moved';
    case SERVER_MOVE_FAILED = 'server.move_failed';
    case SERVER_DELETED = 'server.deleted';
    case SERVER_DELETE_FAILED = 'server.delete_failed';

    case BANDWIDTH_WARNING = 'bandwidth.warning';
    case BANDWIDTH_EXCEEDED = 'bandwidth.exceeded';
    case BANDWIDTH_RESET = 'bandwidth.reset';

    case BACKUP_COMPLETED = 'backup.completed';
    case BACKUP_FAILED = 'backup.failed';
    case BACKUP_RESTORED = 'backup.restored';
    case BACKUP_RESTORE_FAILED = 'backup.restore_failed';

    case NODE_UNREACHABLE = 'node.unreachable';
    case NODE_RECOVERED = 'node.recovered';
}
