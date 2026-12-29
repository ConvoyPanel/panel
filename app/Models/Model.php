<?php

namespace App\Models;

use App\Exceptions\Model\DataValidationException;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model as IlluminateModel;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

abstract class Model extends IlluminateModel
{
    use HasFactory;

    /**
     * Set to true to return immutable Carbon date instances from the model.
     */
    protected bool $immutableDates = false;

    /**
     * Determines if the model should undergo data validation before it is saved
     * to the database.
     */
    protected bool $skipValidation = false;

    protected static Factory $validatorFactory;

    public static array $validationRules = [];

    /**
     * Listen for the model saving event and fire off the validation
     * function before it is saved.
     *
     * @throws BindingResolutionException
     */
    protected static function boot(): void
    {
        parent::boot();

        static::$validatorFactory = Container::getInstance()->make(Factory::class);

        // Returns nothing on purpose. Eloquent dispatches model events with
        // `until()`, so any non-null return halts the rest of the chain -- and
        // this listener is registered first, by every model in the app. A bare
        // `return true` here silently disabled every `saving` listener a
        // subclass added afterwards, which is not a failure anything reports:
        // the code simply never runs. Validation still stops a bad save by
        // throwing, which is the only signal that was ever load-bearing.
        static::saving(function (Model $model): void {
            try {
                $model->validate();
            } catch (ValidationException $exception) {
                throw new DataValidationException($exception->validator, $model);
            }
        });
    }

    /**
     * Returns the model key to use for route model binding. By default, we'll
     * assume every model uses a UUID field for this. If the model does not have
     * a UUID and is using a different key it should be specified on the model
     * itself.
     *
     * You may also optionally override this on a per-route basis by declaring
     * the key name in the URL definition, like "{user:id}".
     */
    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * A value that isn't a UUID matches nothing when binding by `uuid`, and one that isn't a
     * number nothing when binding by an integer ID. The columns are Postgres `uuid`s and
     * `bigint`s, which answer any other text with an error, so `/backups/foo` and
     * `/users/foo` were a 500 rather than a 404. Child bindings
     * (`/servers/{server}/backups/{backup}`) come through here too.
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $column = Str::afterLast($field ?? $this->getRouteKeyName(), '.');

        $refused = match (true) {
            $column === 'uuid' => ! Str::isUuid((string) $value),
            // 18 digits always fit a bigint.
            $column === $this->getKeyName() && $this->getKeyType() === 'int' => ! ctype_digit((string) $value) || strlen((string) $value) > 18,
            default => false,
        };

        if ($refused) {
            return $query->whereRaw('false');
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }

    /**
     * Set the model to skip validation when saving.
     */
    public function skipValidation(): static
    {
        $this->skipValidation = true;

        return $this;
    }

    /**
     * Returns the validator instance used by this model.
     */
    public function getValidator(): Validator
    {
        $rules = $this->exists ? static::getRulesForUpdate($this) : static::getRules();

        $validator = static::$validatorFactory->make([], $rules);

        if (! $validator instanceof Validator) {
            throw new \LogicException('Expected Laravel validation factory to return a concrete validator.');
        }

        return $validator;
    }

    /**
     * Returns the rules associated with this model.
     */
    public static function getRules(): array
    {
        $rules = static::$validationRules;
        foreach ($rules as &$rule) {
            $rule = is_array($rule) ? $rule : explode('|', $rule);
        }

        return $rules;
    }

    /**
     * Returns the rules for a specific field. If the field is not found an empty
     * array is returned.
     */
    public static function getRulesForField(string $field): array
    {
        return Arr::get(static::getRules(), $field) ?? [];
    }

    /**
     * Returns the rules associated with the model, specifically for updating the given model
     * rather than just creating it.
     */
    public static function getRulesForUpdate(
        IlluminateModel|int|string $model,
        string $column = 'id',
    ): array {
        if ($model instanceof self) {
            [$id, $column] = [$model->getKey(), $model->getKeyName()];
        }

        $rules = static::getRules();
        foreach ($rules as $key => &$data) {
            // For each rule in a given field, iterate over it and confirm if the rule
            // is one for a unique field. If that is the case, append the ID of the current
            // working model, so we don't run into errors due to the way that field validation
            // works.
            foreach ($data as &$datum) {
                if (! is_string($datum) || ! Str::startsWith($datum, 'unique')) {
                    continue;
                }

                [, $args] = explode(':', $datum);
                $args = explode(',', $args);

                $datum = Rule::unique($args[0], $args[1] ?? $key)->ignore($id ?? $model, $column);
            }
        }

        return $rules;
    }

    /**
     * Determines if the model is in a valid state or not.
     */
    public function validate(): void
    {
        if ($this->skipValidation) {
            return;
        }

        $validator = $this->getValidator();
        $validator->setData(
            // Trying to do self::toArray() here will leave out keys based on the whitelist/blacklist
            // for that model. Doing this will return all the attributes in a format that can
            // properly be validated.
            $this->addCastAttributesToArray(
                $this->getAttributes(),
                // Laravel 13 documents this as a keyed array, but it is the list
                // getMutatedAttributes() returns and is only searched with in_array().
                // @phpstan-ignore argument.type
                $this->getMutatedAttributes(),
            ),
        );

        if (! $validator->passes()) {
            throw new ValidationException($validator);
        }
    }

    /**
     * The names of the attributes the last save changed, without the timestamp
     * columns.
     *
     * Eloquent sets `updated_at` on every save that changes something, so
     * getChanges() lists it whenever the save lands in a later second than the
     * previous one. An audit entry built from it would then say the user
     * changed "name and updated at".
     *
     * @return list<string>
     */
    public function getChangedAttributeNames(): array
    {
        return array_values(array_diff(
            array_keys($this->getChanges()),
            array_filter([$this->getCreatedAtColumn(), $this->getUpdatedAtColumn()]),
        ));
    }

    /**
     * Return a timestamp as DateTime object.
     */
    protected function asDateTime(mixed $value): Carbon|CarbonImmutable
    {
        if (! $this->immutableDates) {
            return parent::asDateTime($value);
        }

        return parent::asDateTime($value)->toImmutable();
    }
}
