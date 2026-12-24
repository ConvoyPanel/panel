<?php

namespace App\Models\Filters;

use App\Models\BackupPolicy;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Support\Database\ColumnValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * The policies that cover a node, by its ID.
 *
 * An ID that no node has is refused. The policies for all nodes would cover it too, so there is no
 * right list for it.
 *
 * @template TPolicy of FirewallPolicy|BackupPolicy
 *
 * @implements Filter<TPolicy>
 */
class FiltersCoveringNode implements Filter
{
    /** @param  Builder<TPolicy>  $query */
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $id = ColumnValue::bigint($value);
        $node = $id === null ? null : Node::query()->find($id);

        if ($node === null) {
            throw ValidationException::withMessages([
                "filter.{$property}" => __('validation.exists', ['attribute' => 'node']),
            ]);
        }

        $query->coveringNode($node);
    }
}
