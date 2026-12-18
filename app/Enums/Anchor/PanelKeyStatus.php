<?php

namespace App\Enums\Anchor;

/** Which of the panel's keys an installation has pinned, as its heartbeat reports it. */
enum PanelKeyStatus: string
{
    /** The primary key: the current one, or the new one during a rotation. */
    case PINNED = 'pinned';
    /** The current key while a rotation is pending. Its next heartbeat reply moves it. */
    case PREVIOUS = 'previous';
    /** A key the panel no longer holds. It refuses every reply until it pins the new one. */
    case RETIRED = 'retired';
    /** No key: an Anchor too old to check one, or one that hasn't pinned it yet. */
    case NONE = 'none';
}
