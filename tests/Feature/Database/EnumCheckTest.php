<?php

use App\Models\User;
use App\Support\Database\EnumCheck;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Every column a model casts to a backed enum has a CHECK constraint allowing exactly that enum's
 * values. When this fails after an enum gained or lost a case, add a migration that calls
 * EnumCheck::sync() with the new list of values, written out, for each column the enum is cast on.
 */

/** Columns deliberately left without one, with why. */
const UNCHECKED_ENUM_COLUMNS = [
    // A log: it keeps events the panel has since renamed or dropped.
    'audit_logs.event',
];

/** @return array<string, array{string, string, class-string<BackedEnum>}> */
function enumCastColumns(): array
{
    $columns = [];

    foreach (glob(app_path('Models').'/{,*/}*.php', GLOB_BRACE) as $file) {
        $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen(app_path('Models')) + 1));

        if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        $model = new $class;

        foreach ($model->getCasts() as $column => $cast) {
            $enum = explode(':', $cast)[0];

            if (enum_exists($enum) && is_subclass_of($enum, BackedEnum::class)) {
                $columns["{$model->getTable()}.{$column}"] = [$model->getTable(), $column, $enum];
            }
        }
    }

    return array_diff_key($columns, array_flip(UNCHECKED_ENUM_COLUMNS));
}

/** @return list<string>|null The values the column's constraint allows, or null without one. */
function allowedByConstraint(string $table, string $column): ?array
{
    $definition = DB::selectOne(
        'SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?',
        [$table, EnumCheck::name($table, $column)],
    )?->definition;

    if ($definition === null) {
        return null;
    }

    preg_match_all("/'((?:[^']|'')*)'::/", $definition, $matches);

    $values = array_map(fn (string $value) => str_replace("''", "'", $value), $matches[1]);
    sort($values);

    return $values;
}

it('checks every enum column against its enum\'s values', function (): void {
    $mismatches = [];

    foreach (enumCastColumns() as $key => [$table, $column, $enum]) {
        $expected = EnumCheck::values($enum);
        sort($expected);
        $allowed = allowedByConstraint($table, $column);

        if ($allowed !== $expected) {
            $mismatches[] = $allowed === null
                ? "{$key} has no constraint"
                : "{$key} allows [".implode(', ', $allowed).'] but '.class_basename($enum).' has ['.implode(', ', $expected).']';
        }
    }

    expect($mismatches)->toBe([], 'Add a migration calling EnumCheck::sync() with the values written out for these columns');
});

it('refuses a value the enum doesn\'t have', function (): void {
    $user = User::factory()->create();

    expect(fn () => DB::table('users')->where('id', $user->id)->update(['type' => 'superuser']))
        ->toThrow(QueryException::class, 'users_type_check');
});

it('stops the migration, naming them, when rows hold values the enum doesn\'t have', function (): void {
    $migration = require database_path('migrations/2026_12_11_000003_check_enum_columns.php');
    $user = User::factory()->create();

    $migration->down();
    DB::table('users')->where('id', $user->id)->update(['type' => 'superuser']);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'users.type has "superuser"');
});
