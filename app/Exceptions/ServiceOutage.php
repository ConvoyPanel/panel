<?php

namespace App\Exceptions;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PDOException;
use RedisException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The panel's database or Redis is down.
 *
 * Every request fails then, in one of a dozen ways depending on what it touched first. This finds
 * the reason behind them, so people read what is wrong and whoever runs the panel reads what to
 * check, instead of "Server Error".
 */
class ServiceOutage extends RuntimeException implements Responsable
{
    private function __construct(public readonly string $service, Throwable $cause)
    {
        parent::__construct((string) str($cause->getMessage())->before(' (Connection: ')->squish(), previous: $cause);
    }

    /** The outage behind an exception, or null when it's about something else. */
    public static function behind(Throwable $exception): ?self
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return $cause;
            }

            if ($cause instanceof PDOException && self::isDatabaseDown($cause)) {
                return new self('postgres', $cause);
            }

            if ($cause instanceof RedisException && self::isRedisDown($cause)) {
                return new self('redis', $cause);
            }
        }

        return null;
    }

    private static function isDatabaseDown(PDOException $exception): bool
    {
        // Class 08 is a connection that failed, 57P0x a server that is stopping or starting,
        // 53300 one with no connection left and 53100 one whose disk is full.
        return preg_match('/SQLSTATE\[(08\w{3}|57P0\d|53[13]00)\]/', $exception->getMessage()) === 1
            || (new LostConnectionDetector)->causedByLostConnection($exception);
    }

    private static function isRedisDown(RedisException $exception): bool
    {
        // MISCONF: its disk is full, so it takes no writes. LOADING: it has just started.
        return preg_match(
            '/connect|went away|getaddrinfo|read error|timed out|refused|MISCONF|LOADING|OOM command/i',
            $exception->getMessage(),
        ) === 1;
    }

    /** One line: the health check asks every few seconds for as long as it lasts. */
    public function report(): void
    {
        Log::error(
            ($this->service === 'postgres' ? 'The panel can\'t reach its database: ' : 'The panel can\'t use Redis: ')
                .$this->getMessage(),
        );
    }

    /** @param Request $request */
    public function toResponse($request): Response
    {
        $message = $this->service === 'postgres'
            ? __('The panel can\'t reach its database. Try again in a minute.')
            : __('The panel can\'t reach Redis, which it needs to run. Try again in a minute.');
        $headers = ['Retry-After' => '30', 'Cache-Control' => 'no-store'];

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => $message,
                'code' => $this->service === 'postgres' ? 'database_unreachable' : 'redis_unreachable',
            ], Response::HTTP_SERVICE_UNAVAILABLE, $headers);
        }

        return response()->view('errors.outage', [
            'message' => $message,
            'service' => $this->service,
        ], Response::HTTP_SERVICE_UNAVAILABLE, $headers);
    }
}
