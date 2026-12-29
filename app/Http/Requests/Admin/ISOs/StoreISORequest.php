<?php

namespace App\Http\Requests\Admin\ISOs;

use App\Http\Requests\BaseApiRequest;
use App\Models\ISO;
use App\Rules\NoBidiControls;
use App\Rules\PublicUrl;
use App\Services\ISOs\ISOService;
use Closure;
use Illuminate\Validation\Validator;

class StoreISORequest extends BaseApiRequest
{
    public function rules(): array
    {
        $rules = ISO::getRules();

        return [
            'name' => [...$rules['name'], new NoBidiControls],
            'file_name' => [...$rules['file_name'], new NoBidiControls],
            'is_admin_only' => $rules['is_admin_only'],

            // A link the operator hosts, or a file they uploaded. Exactly one:
            // both answer the same question, so accepting both would only leave
            // a question about which one a node was given.
            // A node downloads the link the first time someone mounts the ISO.
            'url' => ['bail', 'nullable', 'required_without:path', 'prohibits:path', 'string', 'max:2048', 'url:http,https', new PublicUrl],
            // Only what the upload endpoint answered with. The path is served to nodes and
            // deleted with the ISO, so it can't be left to name another file on the disk.
            'path' => [
                'bail', 'nullable', 'required_without:url', 'prohibits:url', 'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! ISO::isUploadPath($value) || ! app(ISOService::class)->hasUpload($value)) {
                        $fail(__('Upload the file again. No uploaded ISO has this path.'));
                    }
                },
            ],

            'sha256' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'size' => 'nullable|numeric|min:0',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('file_name')) {
                    return;
                }

                // The file name is what the ISO is called on every node it ever
                // lands on, so two library entries sharing one would fight over
                // the same file.
                if (ISO::where('file_name', $this->string('file_name'))->exists()) {
                    $validator->errors()->add(
                        'file_name',
                        __('validation.unique', ['attribute' => 'file name']),
                    );
                }
            },
        ];
    }
}
