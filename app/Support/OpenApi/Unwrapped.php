<?php

namespace App\Support\OpenApi;

use Attribute;

/**
 * This collection is built `->withoutWrapping()`, so it is a plain list where one directly in a
 * returned Data object is otherwise `{"data": [...]}`. Only the API reference reads it.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Unwrapped {}
