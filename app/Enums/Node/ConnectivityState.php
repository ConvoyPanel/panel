<?php

namespace App\Enums\Node;

/** How one connection path to or from a node is doing, as the connectivity card shows it. */
enum ConnectivityState: string
{
    case OK = 'ok';

    /** Works, but something needs attention: settings not applied yet, an old Anchor. */
    case WARNING = 'warning';

    case FAILED = 'failed';

    /** Not checked yet, or the last check is too old to stand behind. */
    case UNKNOWN = 'unknown';

    /** The path does not exist on this node, such as anything to do with an agent it does not have. */
    case OFF = 'off';
}
