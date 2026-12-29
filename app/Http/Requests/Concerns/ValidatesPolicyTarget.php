<?php

namespace App\Http\Requests\Concerns;

use App\Support\NodeTags;
use Illuminate\Validation\Rule;

/**
 * Who a policy covers: `applies_to_all_nodes`, or else the servers on nodes
 * with `node_tags`, or the servers with `server_tags`. Never both lists.
 */
trait ValidatesPolicyTarget
{
    /** @return array<string, list<mixed>> */
    protected function targetRules(string $presence): array
    {
        $unlessEverywhere = 'exclude_unless:applies_to_all_nodes,false,0';

        return [
            'applies_to_all_nodes' => [$presence, 'boolean'],
            'node_tags' => [$unlessEverywhere, Rule::requiredIf(blank($this->input('server_tags'))), 'array', 'max:'.NodeTags::MAX_COUNT],
            'node_tags.*' => NodeTags::rules('node_tags')['node_tags.*'],
            'server_tags' => [
                $unlessEverywhere,
                'array',
                'max:'.NodeTags::MAX_COUNT,
                function (string $attribute, mixed $value, $fail): void {
                    if (filled($value) && filled($this->input('node_tags'))) {
                        $fail(__('A policy can cover tagged nodes or tagged servers, not both.'));
                    }
                },
            ],
            'server_tags.*' => NodeTags::rules('server_tags')['server_tags.*'],
        ];
    }

    protected function normalizeTarget(): void
    {
        foreach (['node_tags', 'server_tags'] as $key) {
            if ($this->has($key)) {
                $this->merge([$key => NodeTags::normalize($this->input($key))]);
            }
        }
    }

    /**
     * The target columns this request sets. A panel-wide policy keeps no tags,
     * and one that changes from one kind of tag to the other drops the first.
     *
     * @return array<string, mixed>
     */
    protected function targetAttributes(): array
    {
        if (! $this->has('applies_to_all_nodes')) {
            return [];
        }

        return [
            'applies_to_all_nodes' => $this->validated('applies_to_all_nodes'),
            'node_tags' => $this->validated('node_tags', []),
            'server_tags' => $this->validated('server_tags', []),
        ];
    }
}
