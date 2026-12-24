<?php

namespace App\Exceptions\Model;

use App\Exceptions\ConvoyException;
use Illuminate\Contracts\Support\MessageProvider;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class DataValidationException extends ConvoyException implements HttpExceptionInterface, MessageProvider
{
    /**
     * The validator instance.
     */
    protected Validator $validator;

    /**
     * The underlying model instance that triggered this exception.
     */
    protected Model $model;

    /**
     * DataValidationException constructor.
     */
    public function __construct(Validator $validator, Model $model)
    {
        $message = sprintf(
            'Could not save %s[%s]: failed to validate data: %s',
            get_class($model),
            $model->getKey(),
            $validator->errors()->toJson()
        );

        parent::__construct($message);

        $this->validator = $validator;
        $this->model = $model;
    }

    /**
     * Return the validator message bag.
     */
    public function getMessageBag(): MessageBag
    {
        return $this->validator->errors();
    }

    /**
     * The same answer as a form request's. It gets this far when two requests race for one unique
     * value, or when a form request allows something the model doesn't.
     */
    public function render(Request $request): ?JsonResponse
    {
        if (! $request->expectsJson()) {
            return null;
        }

        return new JsonResponse([
            'message' => $this->getMessageBag()->first(),
            'errors' => $this->getMessageBag()->getMessages(),
        ], $this->getStatusCode());
    }

    /**
     * Return the status code for this request.
     */
    public function getStatusCode(): int
    {
        return JsonResponse::HTTP_UNPROCESSABLE_ENTITY;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function getValidator(): Validator
    {
        return $this->validator;
    }

    public function getModel(): Model
    {
        return $this->model;
    }
}
