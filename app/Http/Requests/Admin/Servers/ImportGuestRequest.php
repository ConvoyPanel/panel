<?php

namespace App\Http\Requests\Admin\Servers;

use App\Enums\Server\AddressImportDecision;
use App\Http\Requests\BaseApiRequest;
use App\Models\Server;
use App\Rules\Hostname;
use App\Rules\NoBidiControls;
use App\Rules\OwnerIsNotAGuest;
use App\Rules\OwnerIsNotSuspended;
use App\Support\NodeTags;
use Illuminate\Validation\Rule;

/**
 * The wizard's answers. Name, hostname and limits take the create form's rules,
 * so an imported server can hold nothing a created one couldn't.
 *
 * Whether each decision fits its address is checked against a fresh read of
 * the guest, in ImportGuestAction, not here.
 */
class ImportGuestRequest extends BaseApiRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if ($this->has('tags')) {
            $this->merge(['tags' => NodeTags::normalize($this->input('tags'))]);
        }
    }

    public function rules(): array
    {
        $rules = Server::getRules();

        return [
            'user_id' => [...$rules['user_id'], new OwnerIsNotAGuest, new OwnerIsNotSuspended],
            'name' => [...$rules['name'], new NoBidiControls],
            'hostname' => [...$rules['hostname'], new NoBidiControls, new Hostname],
            ...NodeTags::rules(),

            'limits' => 'required|array',
            'limits.bandwidth' => $rules['bandwidth_limit'],
            'limits.speed_limit' => $rules['speed_limit'],
            'limits.backups' => 'required|array',
            'limits.backups.count' => $rules['backup_count_limit'],
            'limits.backups.size' => $rules['backup_size_limit'],

            'digest' => 'required|string',

            'addresses' => 'present|array',
            'addresses.*.ip' => 'required|ip',
            'addresses.*.decision' => ['required', Rule::enum(AddressImportDecision::class)],
            'addresses.*.address_block_id' => 'sometimes|nullable|integer',

            'remove_interfaces' => 'present|array',
            'remove_interfaces.*' => ['string', 'regex:/^net[1-9][0-9]*$/'],
        ];
    }
}
