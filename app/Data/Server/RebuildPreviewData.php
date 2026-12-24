<?php

namespace App\Data\Server;

use App\Support\OpenApi\Unwrapped;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/** What a rebuild does to the server's disks. A rebuild itself answers with the same. */
class RebuildPreviewData extends Data
{
    public function __construct(
        /**
         * Every disk that is erased, the system disk first. Empty when the server has none yet.
         *
         * @var DataCollection<int, ErasedDiskData>
         */
        #[Unwrapped]
        #[LiteralTypeScriptType('App.Data.Server.ErasedDiskData[]')]
        public DataCollection $erasedDisks,
    ) {}

    /** @param  Collection<int, ErasedDiskData>  $disks */
    public static function of(Collection $disks): self
    {
        return new self(ErasedDiskData::collect(
            $disks->sortByDesc('isPrimary')->values()->all(),
            DataCollection::class,
        )->withoutWrapping());
    }
}
