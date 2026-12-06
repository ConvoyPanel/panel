<?php

namespace App\Enums\Anchor;

/**
 * The one question every console path asks an installation, with the reasons it
 * can answer no ordered from "nothing has happened yet" to "something is wrong".
 */
enum AnchorCompatibility: string
{
    case UNENROLLED = 'unenrolled';
    case OFFLINE = 'offline';
    case INCOMPATIBLE = 'incompatible';
    case COMPATIBLE = 'compatible';
}
