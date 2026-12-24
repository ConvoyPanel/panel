<?php

namespace App\Data;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class PaginationMeta extends Data
{
    public function __construct(
        public int $total,
        public int $count,
        public int $perPage,
        public int $currentPage,
        public int $totalPages,
    ) {}

    public static function fromPaginator(LengthAwarePaginator $paginator): self
    {
        return new self(
            total: $paginator->total(),
            count: count($paginator->items()),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
            totalPages: $paginator->lastPage(),
        );
    }

    /**
     * A page of a list, as every list answers: the entries under `data`, and the page beside them.
     *
     * @param  class-string<Data>  $dataClass
     * @return array{data: DataCollection, pagination: self}
     */
    public static function paginate(LengthAwarePaginator $paginator, string $dataClass): array
    {
        return [
            'data' => $dataClass::collect($paginator->items(), DataCollection::class),
            'pagination' => self::fromPaginator($paginator),
        ];
    }
}
