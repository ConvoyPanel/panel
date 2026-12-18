<?php

namespace App\Http\Requests\Admin\AddressBlockGroups;

use App\Http\Requests\BaseApiRequest;
use App\Models\AddressBlockGroup;
use App\Rules\NoBidiControls;

class AddressBlockGroupRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $rules = AddressBlockGroup::getRules();
        $rules['name'][] = new NoBidiControls;

        return $rules;
    }
}
