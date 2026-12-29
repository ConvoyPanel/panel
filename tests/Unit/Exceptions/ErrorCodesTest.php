<?php

use App\Enums\Node\ConnectionErrorCode;
use App\Exceptions\HasErrorCode;
use App\Exceptions\Http\RefusedException;
use App\Support\Api\ErrorCode;
use App\Support\OpenApi\ErrorCatalog;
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
        ->map(fn (SplFileInfo $file): string => str_replace(base_path().'/', '', $file->getPathname()))
        ->filter(fn (string $path): bool => str_ends_with($path, '.php') && ! str($path)->startsWith(MACHINE_ENDPOINTS))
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

            return array_map(fn (string $match): string => "{$path}: ".str($match)->squish()->limit(80), $matches[0]);
        })
        ->all();

    expect($bare)->toBe([]);
});

it('gives every exception that answers a request a code', function () {
    $without = collect(sourceFiles())
        ->filter(fn (string $path): bool => str_starts_with($path, 'app/Exceptions/'))
        ->map(fn (string $path): string => str_replace(['app/', '/', '.php'], ['App\\', '\\', ''], $path))
        ->filter(fn (string $class): bool => is_subclass_of($class, HttpException::class)
            && ! is_subclass_of($class, HasErrorCode::class))
        ->values()
        ->all();

    expect($without)->toBe([]);
});

it('lists every code in the API reference', function () {
    // These pick one of several codes.
    $choosing = [
        'app/Exceptions/Http/Api/MalformedRequestException.php',
        'app/Exceptions/Http/Server/ServerUnavailableException.php',
        'app/Exceptions/Service/Backup/BackupArchiveMissingException.php',
    ];

    $used = collect([...sourceFiles(), 'bootstrap/app.php'])
        ->flatMap(function (string $path) use ($choosing) {
            $source = File::get(base_path($path));

            preg_match_all("/RefusedException::\\w+\\(\\s*'(\\w+)'|'code' => '(\\w+)'/", $source, $literals);
            preg_match_all('/function errorCode\(\): string\s*\{(.*?)\n {4}\}/s', $source, $methods);
            preg_match_all("/'([a-z]+(?:_[a-z]+)+)'/", implode(in_array($path, $choosing, true) ? [$source] : $methods[1]), $chosen);

            return [...$literals[1], ...$literals[2], ...$chosen[1]];
        })
        ->merge(array_column(ConnectionErrorCode::cases(), 'value'))
        ->merge(ErrorCode::BY_STATUS)
        // What Proxmox and the database answered.
        ->merge(['guest_missing', 'server_locked', 'node_error', 'database_unreachable', 'redis_unreachable'])
        ->filter()
        ->unique()
        ->sort()
        ->values();

    $listed = collect([ErrorCatalog::COMMON, ErrorCatalog::APPLICATION, ErrorCatalog::CLIENT])
        ->flatMap(fn (array $codes): array => array_keys($codes))
        ->merge(ErrorCatalog::PANEL_ONLY)
        ->sort()
        ->values();

    expect($used->diff($listed)->values()->all())->toBe([])
        ->and($listed->diff($used)->values()->all())->toBe([])
        ->and($listed->duplicates()->all())->toBe([]);
});

it('documents the common codes as the API reference has them', function () {
    preg_match_all('/^\| (\d{3}) \| `(\w+)` \|/m', File::get(base_path('docs/api.md')), $rows);
    $documented = array_combine($rows[2], array_map(intval(...), $rows[1]));
    $listed = array_map(fn (array $entry) => $entry[0], [...ErrorCatalog::COMMON, ...ErrorCatalog::APPLICATION, ...ErrorCatalog::CLIENT]);

    // The table leaves out the codes of single endpoints, and says so.
    expect(array_diff_assoc($documented, $listed))->toBe([])
        ->and($documented)->toHaveKeys(['server_locked', 'server_build_not_saved', 'node_unreachable']);
});

it('gives an error without a code of its own the one of its status', function () {
    Route::get('/api/client/v1/__gone', fn () => abort(404));
    Route::get('/api/client/v1/__broken', fn (): never => throw new LogicException('secret'));
    config(['app.debug' => false]);

    getJson('/api/client/v1/__gone')->assertNotFound()->assertJsonPath('code', 'not_found');
    getJson('/api/client/v1/__broken')->assertStatus(500)->assertExactJson(['message' => 'Server Error', 'code' => 'server_error']);
    getJson('/api/client/v1/servers')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.', 'code' => 'unauthenticated']);
});

it('answers with the status, the message and the code', function () {
    Route::get('/api/refused', fn (): never => throw RefusedException::conflict('relay_in_use', 'Move these nodes first.'));
    Route::get('/api/limited', fn (): never => throw RefusedException::tooManyRequests('backup_rate_limited', 'Later.', 30));

    getJson('/api/refused')
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Move these nodes first.', 'code' => 'relay_in_use']);

    getJson('/api/limited')
        ->assertStatus(429)
        ->assertHeader('Retry-After', '30')
        ->assertJsonPath('code', 'backup_rate_limited');
});
