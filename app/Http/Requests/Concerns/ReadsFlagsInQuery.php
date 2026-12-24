<?php

namespace App\Http\Requests\Concerns;

/**
 * Takes `true` and `false` for a flag in the address, where a delete can have it. Everything is
 * text there, and Laravel's `boolean` rule only knows `1` and `0` as text.
 */
trait ReadsFlagsInQuery
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        foreach ($this->query->all() as $name => $value) {
            if (in_array($value, ['true', 'false'], true)) {
                $this->query->set($name, $value === 'true');
            }
        }
    }
}
