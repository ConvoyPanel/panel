<?php

use App\Exceptions\ServiceOutage;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Console\Exception\CommandNotFoundException;

function databaseDown(): QueryException
{
    return new QueryException('pgsql', 'select * from "users"', [], new PDOException(
        'SQLSTATE[08006] [7] connection to server at "postgres" (172.18.0.2), port 5432 failed: Connection refused',
    ));
}

/** What a browser gets for an exception. The SPA's catch-all route is in the way of a test route. */
function pageFor(Throwable $exception): TestResponse
{
    return TestResponse::fromBaseResponse(
        app(ExceptionHandler::class)->render(Request::create('/'), $exception),
    );
}

it('says which service is down instead of "Server Error"', function (Throwable $cause, string $service, string $code) {
    Log::spy();
    Route::get('/api/outage', fn (): never => throw $cause);

    pageFor($cause)
        ->assertServiceUnavailable()
        ->assertHeader('Retry-After', '30')
        ->assertSee('Try again in a minute.')
        ->assertSee("sudo convoy logs {$service}")
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('172.18.0.2');

    $this->getJson('/api/outage')
        ->assertServiceUnavailable()
        ->assertJsonPath('code', $code)
        ->assertDontSee('172.18.0.2');

    // One line, with the reason and no stack trace.
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, $context = []): bool => str_contains($message, 'Connection refused') && $context === []);
})->with([
    'the database' => [fn (): QueryException => databaseDown(), 'postgres', 'database_unreachable'],
    'Redis' => [fn (): RedisException => new RedisException('Connection refused'), 'redis', 'redis_unreachable'],
]);

it('leaves an ordinary database error alone', function () {
    expect(ServiceOutage::behind(new PDOException('SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key')))->toBeNull()
        ->and(ServiceOutage::behind(new RedisException('WRONGTYPE Operation against a key')))->toBeNull()
        ->and(ServiceOutage::behind(new RuntimeException('x', previous: databaseDown())))->toBeInstanceOf(ServiceOutage::class)
        ->and(ServiceOutage::behind(new RedisException('MISCONF Redis is configured to save RDB snapshots, but it\'s currently unable to persist to disk')))->toBeInstanceOf(ServiceOutage::class);
});

it('fails the health check while Redis takes no writes', function () {
    $this->get('/up')->assertOk();

    // In debug mode the route throws instead.
    config(['queue.default' => 'redis', 'app.debug' => false]);
    Redis::shouldReceive('connection->setex')->once()->andThrow(new RedisException('MISCONF Redis is configured to save RDB snapshots'));

    $this->get('/up')->assertInternalServerError();
});

it('leaves a mistyped command out of the log', function () {
    Exceptions::fake();

    report(new CommandNotFoundException('Command "nosuch" is not defined.'));

    Exceptions::assertNothingReported();
});

it('shows an unexpected error and maintenance in the panel\'s own look', function () {
    config(['app.debug' => false]);

    pageFor(new LogicException('secret detail'))
        ->assertInternalServerError()
        ->assertSee('Something went wrong')
        ->assertSee('convoy logs web --errors')
        ->assertDontSee('secret detail');

    expect(view('errors.503')->render())->toContain('The panel is down for maintenance');
});
