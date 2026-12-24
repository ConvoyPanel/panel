<?php

namespace App\Exceptions\Http\Api;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The body can't be read, so there is nothing to validate. */
class MalformedRequestException extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $errorCode, string $message)
    {
        parent::__construct($status, $message);
    }

    public static function invalidJson(string $reason): self
    {
        return new self(400, 'invalid_json', __("The body isn't valid JSON: :reason.", ['reason' => $reason]));
    }

    public static function unsupportedType(string $type): self
    {
        return new self(415, 'unsupported_media_type', __("The body's Content-Type is :type. Send JSON, with Content-Type: application/json.", ['type' => $type]));
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
