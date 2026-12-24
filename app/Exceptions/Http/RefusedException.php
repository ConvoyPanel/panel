<?php

namespace App\Exceptions\Http;

use App\Exceptions\HasErrorCode;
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
class RefusedException extends HttpException implements HasErrorCode
{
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

    public static function badRequest(string $code, string $message, ?Throwable $previous = null): self
    {
        return new self(Response::HTTP_BAD_REQUEST, $code, $message, $previous);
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

    public static function unprocessable(string $code, string $message): self
    {
        return new self(Response::HTTP_UNPROCESSABLE_ENTITY, $code, $message);
    }

    public static function tooManyRequests(string $code, string $message, int $retryAfter): self
    {
        return new self(Response::HTTP_TOO_MANY_REQUESTS, $code, $message, headers: ['Retry-After' => (string) $retryAfter]);
    }

    public static function unavailable(string $code, string $message, ?Throwable $previous = null): self
    {
        return new self(Response::HTTP_SERVICE_UNAVAILABLE, $code, $message, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
