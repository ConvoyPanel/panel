<?php

namespace App\Http\Requests;

use App\Models\SystemActor;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Webmozart\Assert\Assert;

abstract class BaseApiRequest extends FormRequest
{
    /**
     * Tracks if the request has been validated internally or not to avoid
     * making duplicate validation calls.
     */
    private bool $hasValidated = false;

    public function authorize(): bool
    {
        $actor = $this->actor();

        // An application token has no role to check. EnforceTokenAbilities has already scoped it.
        return $actor instanceof SystemActor || $actor->isAdmin();
    }

    /**
     * The caller. `user()` is typed as a User, but on /api/application Sanctum resolves an
     * application token to the SystemActor that owns it.
     */
    protected function actor(): User|SystemActor|null
    {
        return $this->user();
    }

    /**
     * Validate that the resource exists and can be accessed prior to booting
     * the validator and attempting to use the data.
     *
     * @throws AuthorizationException
     */
    protected function prepareForValidation(): void
    {
        if (! $this->passesAuthorization()) {
            $this->failedAuthorization();
        }

        $this->hasValidated = true;
    }

    /*
     * Determine if the request passes the authorization check as well
     * as the exists check.
     *
     * @return bool
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
     */
    protected function passesAuthorization(): bool
    {
        // If we have already validated we do not need to call this function
        // again. This is needed to work around Laravel's normal auth validation
        // that occurs after validating the request params since we are doing auth
        // validation in the prepareForValidation() function.
        if ($this->hasValidated) {
            return true;
        }

        if (! parent::passesAuthorization()) {
            return false;
        }

        // Only let the user know that a resource does not exist if they are
        // authenticated to access the endpoint. This avoids exposing that
        // an item exists (or does not exist) to the user until they can prove
        // that they have permission to know about it.
        if ($this->attributes->get('is_missing_model', false)) {
            throw new NotFoundHttpException(trans('exceptions.api.resource_not_found'));
        }

        return true;
    }

    /**
     * Stops at the first failure on any field that has to be an integer or a uuid. The rules
     * after those look the value up, and Postgres refuses to compare a bigint or uuid column
     * with anything else, which would be a 500 rather than a validation error.
     *
     * @return array<string, mixed>
     */
    protected function validationRules()
    {
        return array_map(function (mixed $rules) {
            $list = is_string($rules) ? explode('|', $rules) : $rules;

            if (! is_array($list) || in_array('bail', $list, true)) {
                return $rules;
            }

            return in_array('integer', $list, true) || in_array('uuid', $list, true)
                ? ['bail', ...$list]
                : $rules;
        }, parent::validationRules());
    }

    /**
     * Checks these fields before anything else. For a request whose other rules, or the code that
     * builds them, look records up by the ids in it: those run whether or not the ids are valid.
     *
     * @param  array<string, mixed>  $rules
     *
     * @throws ValidationException
     */
    protected function validateFirst(array $rules): void
    {
        Validator::make($this->all(), $rules)->validate();
    }

    public function requiredToOptional(array $rules): array
    {
        foreach ($rules as &$rule) {
            if (is_string($rule)) {
                $rule = str_replace('required', 'sometimes', $rule);
            }

            if (is_array($rule)) {
                $rule = $this->requiredToOptional($rule);
            }
        }

        return $rules;
    }

    /**
     * Returns the named route parameter and asserts that it is a real model that
     * exists in the database.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $expect
     * @return T
     *
     * @noinspection PhpDocSignatureInspection
     */
    public function parameter(string $key, string $expect): Model
    {
        $route = $this->route();

        // Only outside routing, which is how the API reference reads rules() to document a
        // request body. An empty model gives it the rule shapes; a real request always has a
        // route and its bound model.
        if ($route === null) {
            return new $expect;
        }

        $value = $route->parameter($key);

        Assert::isInstanceOf($value, $expect);
        Assert::true($value->exists);

        return $value;
    }
}
