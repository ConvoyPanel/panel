<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Tags group nodes (a site, a hardware class, a customer) and servers (what a
 * policy should cover). Both take the same form.
 *
 * A tag is lowercase letters, digits and hyphens. Input is lowercased and
 * trimmed before it is validated, so `FRA ` and `fra` are the same tag.
 */
final class NodeTags
{
    public const MAX_LENGTH = 63;

    public const MAX_COUNT = 32;

    /** @return array<string, list<mixed>> */
    public static function rules(string $field = 'tags'): array
    {
        return [
            $field => ['sometimes', 'array', 'max:'.self::MAX_COUNT],
            "{$field}.*" => ['string', 'max:'.self::MAX_LENGTH, 'regex:/^[a-z0-9][a-z0-9-]*$/'],
        ];
    }

    /**
     * Lowercased, trimmed, de-duplicated and sorted. Anything that is not a
     * list of strings is returned untouched for validation to reject.
     */
    public static function normalize(mixed $tags): mixed
    {
        if (! is_array($tags) || array_filter($tags, fn ($tag): bool => ! is_string($tag)) !== []) {
            return $tags;
        }

        $tags = array_map(fn (string $tag) => Str::lower(trim($tag)), $tags);
        $tags = array_values(array_unique(array_filter($tags, fn (string $tag): bool => $tag !== '')));
        sort($tags);

        return $tags;
    }
}
