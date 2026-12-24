<?php

namespace App\Enums\Node;

/** What the panel does to a server once changes to nodes are no longer paused. */
enum NodeChangeKind: string
{
    /** It's suspended in Convoy and runs, so it is stopped. */
    case STOP = 'stop';

    /** Convoy knows only the start of a migration, and undoes it. */
    case UNDO_MIGRATION = 'undo_migration';

    /** The VM on the old node may be gone, so the server is moved to the new one. */
    case FINISH_MIGRATION = 'finish_migration';

    /** Its settings are applied again after a restore from a backup. */
    case FINISH_RESTORE = 'finish_restore';
}
