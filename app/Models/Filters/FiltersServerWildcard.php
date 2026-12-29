<?php

namespace App\Models\Filters;

use App\Data\PaginationMeta;
use App\Data\Server\ServerData;
use App\Data\Server\ServerMatchData;
use App\Enums\Admin\AdminPermission;
use App\Enums\Server\ServerSearchField;
use App\Models\Address;
use App\Models\Server;
use App\Support\Database\ColumnValue;
use App\Support\Viewer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\LaravelData\DataCollection;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * Searches servers by name, hostname, UUID and IP address, and for staff by VMID and by the
 * owner's name or, for a role that reads accounts, email. `paginate()` says which of them a row was found by.
 */
class FiltersServerWildcard implements Filter
{
    /** @param  bool  $isStaff  Customers aren't told about a VMID, or whose account a shared server is on. */
    public function __construct(private bool $isStaff = true) {}

    public function __invoke(Builder $query, $value, string $property): void
    {
        $value = trim(SearchTerm::from($value));

        if ($value === '') {
            return;
        }

        $query->where(function (Builder $query) use ($value) {
            $query->whereLike('servers.hostname', "%{$value}%")
                ->orWhereLike('servers.name', "%{$value}%")
                // A uuid has no LIKE of its own.
                ->orWhereLike(DB::raw('servers.uuid::text'), "%{$value}%")
                ->orWhereLike('servers.uuid_short', "%{$value}%");

            if (AddressSearch::isFor($value)) {
                $query->orWhereHas('addresses', fn (Builder $addresses): Builder => AddressSearch::apply($addresses, $value));
            }

            if (! $this->isStaff) {
                return;
            }

            if (($vmid = ColumnValue::integer($value)) !== null) {
                $query->orWhere('servers.vmid', $vmid);
            }

            $query->orWhereHas('user', fn (Builder $users) => $users
                ->whereLike('name', "%{$value}%")
                ->when(! Viewer::isStaffWithout(AdminPermission::USERS_READ), fn (Builder $users) => $users->orWhereLike('email', "%{$value}%")));
        });
    }

    /**
     * A page of servers for the request, each with what the search found it by when
     * that isn't its name.
     *
     * @param  LengthAwarePaginator<int, Server>  $servers
     * @return array{data: DataCollection<int, ServerData>, pagination: PaginationMeta}
     */
    public function paginate(LengthAwarePaginator $servers, Request $request): array
    {
        // Not `filter.*`, which is the value of every filter.
        $term = trim(SearchTerm::from($request->input('filter')['*'] ?? null));

        $matches = $term === '' ? [] : $this->matches($servers->items(), $term);
        $page = PaginationMeta::paginate($servers, ServerData::class);

        foreach ($page['data'] as $server) {
            if (isset($matches[$server->id])) {
                $server->match = $matches[$server->id];
            }
        }

        return $page;
    }

    /**
     * @param  array<Server>  $servers
     * @return array<int, ServerMatchData>
     */
    private function matches(array $servers, string $term): array
    {
        $contains = fn (?string $text) => Str::contains((string) $text, $term, ignoreCase: true);

        $unexplained = collect($servers)->reject(fn (Server $server) => $contains($server->name));
        $addresses = AddressSearch::isFor($term) && $unexplained->isNotEmpty()
            ? AddressSearch::apply(Address::query()->whereIn('server_id', $unexplained->pluck('id')), $term)
                ->orderBy('ip')
                ->get(['id', 'server_id', 'ip'])
                ->groupBy('server_id')
            : collect();

        return $unexplained
            ->mapWithKeys(fn (Server $server): array => [$server->id => match (true) {
                $contains($server->hostname) => new ServerMatchData(ServerSearchField::HOSTNAME, $server->hostname),
                $addresses->has($server->id) => new ServerMatchData(ServerSearchField::ADDRESS, $addresses[$server->id][0]->ip),
                $this->isStaff && (string) $server->vmid === $term => new ServerMatchData(ServerSearchField::VMID, $term),
                $contains($server->uuid) => new ServerMatchData(ServerSearchField::UUID, $server->uuid),
                $this->isStaff && $server->user !== null => new ServerMatchData(
                    ServerSearchField::OWNER,
                    $contains($server->user->name) ? $server->user->name : $server->user->email,
                ),
                default => null,
            }])
            ->filter()
            ->all();
    }
}
