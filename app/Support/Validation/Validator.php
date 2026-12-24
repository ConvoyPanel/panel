<?php

namespace App\Support\Validation;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator as BaseValidator;

/** Laravel's validator, with messages that name what the request can change. */
class Validator extends BaseValidator
{
    /**
     * Leaves out what's wrong inside a group that is itself missing. It would list every field of
     * the group as required, those a request can leave out included.
     */
    public function passes(): bool
    {
        $passes = parent::passes();

        foreach ($this->messages->keys() as $field) {
            for ($group = $field; str_contains($group, '.');) {
                $group = Str::beforeLast($group, '.');

                if ($this->messages->has($group) && ! is_array(Arr::get($this->data, $group))) {
                    $this->messages->forget($field);
                }
            }
        }

        return $passes;
    }

    /** One inside a group by its name in the request, not as "settings.node id". */
    public function getDisplayableAttribute($attribute)
    {
        $name = parent::getDisplayableAttribute($attribute);

        return str_contains($attribute, '.') && $name === str_replace('_', ' ', Str::snake($attribute)) ? $attribute : $name;
    }
}
