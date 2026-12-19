<?php

namespace App\Http\Requests\Admin\AddressBlocks;

use App\Http\Requests\BaseApiRequest;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Server;
use App\Services\Addresses\AddressReachabilityService;
use Illuminate\Contracts\Validation\Validator;

class MoveAddressBlockRequest extends BaseApiRequest
{
    /** How many stranded servers the error names before it counts the rest. */
    private const NAMED_SERVERS = 3;

    public function rules(): array
    {
        return [
            'address_block_group_id' => 'required|integer|exists:address_block_groups,id',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var AddressBlock $block */
            $block = $this->parameter('address_block', AddressBlock::class);
            $source = $block->addressBlockGroup;
            $target = AddressBlockGroup::findOrFail($this->integer('address_block_group_id'));

            if ($target->is($source)) {
                $validator->errors()->add('address_block_group_id', 'The block is already in this pool.');

                return;
            }

            $refusal = $source->natPoolRefusal('Its block can’t move to another pool.')
                ?? $target->natPoolRefusal('It can’t take another block.');

            if ($refusal !== null) {
                $validator->errors()->add('address_block_group_id', $refusal);

                return;
            }

            $stranded = app(AddressReachabilityService::class)->serversStrandedByMove($block, $target);

            if ($stranded->isEmpty()) {
                return;
            }

            $one = $stranded->count() === 1;
            $names = $stranded->map(fn (Server $server) => $server->name);

            if ($names->count() > self::NAMED_SERVERS) {
                $more = $names->count() - self::NAMED_SERVERS;
                $names = $names->take(self::NAMED_SERVERS)->push("{$more} more");
            }

            $validator->errors()->add('address_block_group_id', sprintf(
                '%s %s addresses from this block, and %s isn’t attached to %s. Attach %s to %s first.',
                $names->join(', ', ' and '),
                $one ? 'uses' : 'use',
                $target->name,
                $one ? 'its network' : 'their networks',
                $target->name,
                $one ? 'it' : 'them',
            ));
        });
    }
}
