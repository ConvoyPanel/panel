<?php

namespace App\Http\Requests\Admin\ISOs;

use App\Http\Requests\BaseApiRequest;
use App\Models\ISO;
use App\Rules\NoBidiControls;
use App\Rules\PublicUrl;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A node has an ISO when a file of its name is on the node's ISO storage, so whatever a node
 * already fetched under the file name stays in use. That sets what may change:
 *
 *  - the label, visibility and file name, freely. A new file name has every node fetch it again;
 *  - the URL of a linked ISO, as a new mirror for the same file. Copies nodes have stay;
 *  - the SHA-256: adding one, or removing it, describes the same file. A different one is a
 *    different file, which needs a new file name so that no node keeps the old copy.
 *
 * An uploaded ISO has no URL, and gets none here.
 */
class UpdateISORequest extends BaseApiRequest
{
    public function rules(): array
    {
        $iso = $this->parameter('iso', ISO::class);
        $rules = ISO::getRules();

        return [
            'name' => [...$rules['name'], new NoBidiControls],
            'is_admin_only' => $rules['is_admin_only'],
            'file_name' => [
                'sometimes',
                'string',
                'ends_with:.iso',
                'max:191',
                Rule::unique('iso_library', 'file_name')->ignore($iso->id),
                new NoBidiControls,
            ],
            'url' => [
                'bail',
                $iso->isHosted() ? 'prohibited' : 'sometimes',
                'string',
                'max:2048',
                'url:http,https',
                // The edit form sends the URL back unchanged, which has to keep working for one
                // added before links were checked.
                ...($this->input('url') === $iso->url ? [] : [new PublicUrl]),
            ],
            'sha256' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || ! $this->has('sha256')) {
                    return;
                }

                $iso = $this->parameter('iso', ISO::class);
                $before = $iso->sha256 === null ? null : strtolower($iso->sha256);
                $after = $this->filled('sha256') ? strtolower((string) $this->input('sha256')) : null;
                $renamed = $this->filled('file_name') && $this->input('file_name') !== $iso->file_name;

                if ($before !== null && $after !== null && $before !== $after && ! $renamed) {
                    $validator->errors()->add(
                        'file_name',
                        __('A new checksum is a new file. Give it a new file name so nodes fetch it again.'),
                    );
                }
            },
        ];
    }
}
