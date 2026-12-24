<?php

use App\Exceptions\HasErrorCode;
use App\Exceptions\Http\RefusedException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\getJson;

/*
| The panel's pages only show a message that comes with a code. A refusal without one reads as
| "something went wrong" there, however good its text is.
*/

/** Read by the Anchor agent and by a guest being installed, never by the panel's pages. */
const MACHINE_ENDPOINTS = [
    'app/Http/Controllers/Anchor/',
    'app/Http/Controllers/Provisioning/',
    'app/Http/Middleware/AnchorAuthenticate.php',
    'app/Services/Anchor/AnchorIdentityService.php',
    'app/Services/Anchor/AnchorSelfRegistrationService.php',
];

function sourceFiles(): array
{
    return collect(File::allFiles(base_path('app')))
        ->map(fn (SplFileInfo $file) => str_replace(base_path().'/', '', $file->getPathname()))
        ->filter(fn (string $path) => str_ends_with($path, '.php') && ! str($path)->startsWith(MACHINE_ENDPOINTS))
        ->values()
        ->all();
}

it('gives every refusal with a message a code', function () {
    $bare = collect(sourceFiles())
        ->flatMap(function (string $path) {
            preg_match_all(
                '/new \\\\?(?:[A-Za-z\\\\]*\\\\)?\w*HttpException\((?!\s*\))|\babort(?:_if|_unless)?\((?:(?!;).)*?__\(/s',
                File::get(base_path($path)),
                $matches,
            );

            return array_map(fn (string $match) => "{$path}: ".str($match)->squish()->limit(80), $matches[0]);
        })
        ->all();

    expect($bare)->toBe([]);
});

it('gives every exception that answers a request a code', function () {
    $without = collect(sourceFiles())
        ->filter(fn (string $path) => str_starts_with($path, 'app/Exceptions/'))
        ->map(fn (string $path) => str_replace(['app/', '/', '.php'], ['App\\', '\\', ''], $path))
        ->filter(fn (string $class) => is_subclass_of($class, HttpException::class)
            && ! is_subclass_of($class, HasErrorCode::class))
        ->values()
        ->all();

    expect($without)->toBe([]);
});

it('answers with the status, the message and the code', function () {
    Route::get('/api/refused', fn () => throw RefusedException::conflict('relay_in_use', 'Move these nodes first.'));
    Route::get('/api/limited', fn () => throw RefusedException::tooManyRequests('backup_rate_limited', 'Later.', 30));

    getJson('/api/refused')
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Move these nodes first.', 'code' => 'relay_in_use']);

    getJson('/api/limited')
        ->assertStatus(429)
        ->assertHeader('Retry-After', '30')
        ->assertJsonPath('code', 'backup_rate_limited');
});
