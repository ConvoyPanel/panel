<?php

namespace App\Exceptions\Http;

use App\Exceptions\HasCustomerMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * A request the panel turns down, with a reason for the person and a code for programs.
 *
 * The panel's own pages only show a message that comes with a code, so a refusal thrown as a bare
 * HttpException reads as "something went wrong" there. An exception that something catches, or that
 * is thrown from several places, still gets its own class.
 *
 * The code names the reason in snake_case ("relay_in_use"), not the status or the action that was
 * refused. It's part of the API: once released it stays, even when the message is reworded.
 */
class RefusedException extends HttpException implements HasCustomerMessage
{
    private ?string $customerMessage = null;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        int $status,
        private readonly string $errorCode,
        string $message,
        ?Throwable $previous = null,
        array $headers = [],
    ) {
        parent::__construct($status, $message, $previous, $headers);
    }

    public static function unauthorized(string $code, string $message): self
    {
        return new self(Response::HTTP_UNAUTHORIZED, $code, $message);
    }

    public static function forbidden(string $code, string $message): self
    {
        return new self(Response::HTTP_FORBIDDEN, $code, $message);
    }

    public static function notFound(string $code, string $message): self
    {
        return new self(Response::HTTP_NOT_FOUND, $code, $message);
    }

    /** The state something is in doesn't allow it right now. */
    public static function conflict(string $code, string $message, ?Throwable $previous = null): self
    {
        return new self(Response::HTTP_CONFLICT, $code, $message, $previous);
    }

    /** What was sent can't be used. */
    public static function unprocessable(string $code, string $message, ?Throwable $previous = null): self
    {
        return new self(Response::HTTP_UNPROCESSABLE_ENTITY, $code, $message, $previous);
    }

    public static function tooManyRequests(string $code, string $message, int $retryAfter): self
    {
        return new self(Response::HTTP_TOO_MANY_REQUESTS, $code, $message, headers: ['Retry-After' => (string) $retryAfter]);
    }

    public static function unavailable(string $code, string $message, ?Throwable $previous = null): self
    {
        return new self(Response::HTTP_SERVICE_UNAVAILABLE, $code, $message, $previous);
    }

    /** What a customer reads instead, for a message that names a node or something else of the provider's. */
    public function forCustomers(string $message): self
    {
        $this->customerMessage = $message;

        return $this;
    }

    public function customerMessage(): string
    {
        return $this->customerMessage ?? $this->getMessage();
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
