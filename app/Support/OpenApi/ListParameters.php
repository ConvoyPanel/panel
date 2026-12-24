<?php

namespace App\Support\OpenApi;

use App\Models\Filters\FiltersCoveringNode;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Sorts\SortsByExpression;
use App\Support\Api\Area;
use App\Support\PerPage;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\BooleanType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Dedoc\Scramble\Support\RouteInfo;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;

/**
 * Adds `page`, `per_page`, `sort` and `filter[...]` to the lists that take them, read from the
 * controller's own `allowedFilters()` and `allowedSorts()` calls so that the reference can't leave
 * one out.
 */
class ListParameters extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $method = $routeInfo->methodNode();

        if ($method === null || $routeInfo->method !== 'get') {
            return;
        }

        $endpoint = 'GET /'.Area::pathIn($routeInfo->route->uri());
        $calls = (new NodeFinder)->find($method, fn (Node $node) => $node instanceof MethodCall || $node instanceof StaticCall);
        $parameters = [];

        foreach ($calls as $call) {
            if ($call instanceof StaticCall && $this->isCall($call, PerPage::class, 'from')) {
                $parameters[] = $this->parameter('page', 'The page to return, from 1.', (new IntegerType)->setMin(1));
                $parameters[] = $this->parameter('per_page', 'How many entries a page has.', (new IntegerType)->setMin(1)
                    ->setMax($this->number($call, 2) ?? PerPage::MAX)
                    ->default($this->number($call, 1) ?? PerPage::DEFAULT));
            }

            if ($call instanceof MethodCall && $this->nameOf($call) === 'allowedSorts') {
                $sorts = array_keys($this->allowed($call->args));
                $parameters[] = $this->parameter(
                    'sort',
                    'What to sort by: `'.implode('`, `', $sorts).'`. Put `-` before it for the reverse.',
                    new StringType,
                );
            }

            if ($call instanceof MethodCall && $this->nameOf($call) === 'allowedFilters') {
                foreach ($this->allowed($call->args) as $name => $type) {
                    $parameters[] = $this->parameter("filter[{$name}]", self::filterText($endpoint, $name, isExact: $type !== null), $type ?? new StringType);
                }
            }
        }

        usort($parameters, fn (Parameter $a, Parameter $b) => $this->order($a) <=> $this->order($b));

        // One the controller also reads itself may already be there, without a text.
        $names = array_map(fn (Parameter $parameter) => $parameter->name, $parameters);
        $operation->parameters = array_values(array_filter(
            $operation->parameters,
            fn (mixed $parameter) => ! $parameter instanceof Parameter || ! in_array($parameter->name, $names, true),
        ));
        $operation->addParameters($parameters);
    }

    /** Paging, then sorting, then the filters in the controller's order. */
    private function order(Parameter $parameter): int
    {
        return match ($parameter->name) {
            'page', 'per_page' => 0,
            'sort' => 1,
            default => 2,
        };
    }

    private static function filterText(string $endpoint, string $name, bool $isExact): string
    {
        return ReferenceCatalog::FILTERS["{$endpoint} {$name}"]
            ?? ReferenceCatalog::FILTERS[$name]
            ?? ($isExact ? 'Only entries with this ' : 'Only entries with this in the ').str_replace('_', ' ', $name).'.';
    }

    private function parameter(string $name, string $description, Type $type): Parameter
    {
        return Parameter::make($name, 'query')->description($description)->setSchema(Schema::fromType($type));
    }

    /**
     * The names in an `allowedSorts()` or `allowedFilters()` call: plain ones, and the first
     * argument of AllowedFilter::exact(), SortsByExpression::text() and the like.
     *
     * @param  array<Node>  $nodes
     * @return array<string, ?Type> null for a plain name, which matches a part of the value
     */
    private function allowed(array $nodes): array
    {
        $allowed = [];

        foreach ($nodes as $node) {
            $value = $node->value ?? $node;

            // `AllowedFilter::exact('state')->nullable()`.
            while ($value instanceof MethodCall) {
                $value = $value->var;
            }

            if ($value instanceof Array_) {
                $allowed += $this->allowed($value->items);
            } elseif ($value instanceof String_) {
                $allowed[$value->value] = null;
            } elseif ($value instanceof StaticCall && $this->isAllowed($value) && ($value->args[0]->value ?? null) instanceof String_) {
                $allowed[$value->args[0]->value->value] = $this->typeOf($value->args[1]->value ?? null);
            }
        }

        return $allowed;
    }

    private function isAllowed(StaticCall $call): bool
    {
        return $call->class instanceof Name
            && in_array($call->class->toString(), [AllowedFilter::class, AllowedSort::class, SortsByExpression::class], true);
    }

    private function typeOf(?Node $filter): Type
    {
        return match (true) {
            $this->isCall($filter, FiltersExactTyped::class, 'bigint'),
            $this->isCall($filter, FiltersExactTyped::class, 'integer'),
            $filter instanceof New_ && $filter->class instanceof Name && $filter->class->toString() === FiltersCoveringNode::class => new IntegerType,
            $this->isCall($filter, FiltersExactTyped::class, 'boolean') => new BooleanType,
            $this->isCall($filter, FiltersExactTyped::class, 'uuid') => (new StringType)->format('uuid'),
            default => new StringType,
        };
    }

    private function isCall(?Node $node, string $class, string $method): bool
    {
        return $node instanceof StaticCall
            && $node->class instanceof Name
            && $node->class->toString() === $class
            && $this->nameOf($node) === $method;
    }

    private function number(StaticCall $call, int $argument): ?int
    {
        $value = $call->args[$argument]->value ?? null;

        return $value instanceof Int_ ? $value->value : null;
    }

    private function nameOf(MethodCall|StaticCall $call): ?string
    {
        return $call->name instanceof Identifier ? $call->name->toString() : null;
    }
}
