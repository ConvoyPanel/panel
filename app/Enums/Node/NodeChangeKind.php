<?php

namespace App\Enums\Node;

/** What the panel does to a server once changes to nodes are no longer paused. */
enum NodeChangeKind: string
{
    /** It's suspended in Convoy and runs, so it is stopped. */
    case STOP = 'stop';

    /** Convoy knows only the start of a migration, and undoes it. */
    case UNDO_MIGRATION = 'undo_migration';
}
