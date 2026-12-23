<?php

namespace App\Http\Requests\Admin\Servers;

use App\Http\Requests\BaseApiRequest;
use App\Models\Server;
use App\Support\NodeTags;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Validator;

/**
 * Tags to add to and take off several servers at once. A server keeps the tags
 * that are in neither list.
 */
class UpdateServerTagsRequest extends BaseApiRequest
{
    public const MAX_SERVERS = 500;

    /** @var Collection<int, Server>|null */
    private ?Collection $servers = null;

    public function rules(): array
    {
        return [
            'servers' => ['required', 'array', 'min:1', 'max:'.self::MAX_SERVERS],
            'servers.*' => ['uuid', 'distinct'],
            ...NodeTags::rules('add'),
            ...NodeTags::rules('remove'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->servers()->count() !== count($this->input('servers'))) {
                    $validator->errors()->add('servers', __("One of these servers doesn't exist anymore."));

                    return;
                }

                $full = $this->servers()->first(fn (Server $server) => count($this->tagsFor($server)) > NodeTags::MAX_COUNT);

                if ($full !== null) {
                    $validator->errors()->add('add', __(':name would have more than :max tags.', [
                        'name' => $full->name,
                        'max' => NodeTags::MAX_COUNT,
                    ]));
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        foreach (['add', 'remove'] as $key) {
            if ($this->has($key)) {
                $this->merge([$key => NodeTags::normalize($this->input($key))]);
            }
        }
    }

    /** @return Collection<int, Server> */
    public function servers(): Collection
    {
        return $this->servers ??= Server::query()->whereIn('uuid', $this->input('servers'))->orderBy('id')->get();
    }

    /**
     * What a server's tags become.
     *
     * @return list<string>
     */
    public function tagsFor(Server $server): array
    {
        $kept = array_diff($server->tags, (array) $this->input('remove', []));

        return NodeTags::normalize([...$kept, ...(array) $this->input('add', [])]);
    }
}
