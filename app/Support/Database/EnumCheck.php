<?php

namespace App\Support\Database;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A CHECK constraint holding a column to the values of a backed enum.
 *
 * Migrations pass the values as literals, never read from the enum: a
 * constraint built from the live enum would quietly allow every case added
 * since, on fresh installs only. A case added to an enum is therefore refused
 * by the database until a migration calls {@see self::sync()} with the new
 * list, and tests/Feature/Database/EnumCheckTest.php fails until one does.
 *
 * A CHECK rather than a Postgres enum type, which can't drop a value.
 */
final class EnumCheck
{
    public static function name(string $table, string $column): string
    {
        return "{$table}_{$column}_check";
    }

    /**
     * Creates or replaces the constraint on TABLE.COLUMN, allowing VALUES.
     *
     * @param  list<string>  $values
     */
    public static function sync(string $table, string $column, array $values): void
    {
        $name = self::name($table, $column);

        DB::statement("ALTER TABLE \"{$table}\" DROP CONSTRAINT IF EXISTS \"{$name}\"");
        DB::statement(sprintf(
            'ALTER TABLE "%s" ADD CONSTRAINT "%s" CHECK ("%s" IN (%s))',
            $table,
            $name,
            $column,
            implode(', ', array_map(fn (string $value) => DB::getPdo()->quote($value), $values)),
        ));
    }

    public static function drop(string $table, string $column): void
    {
        DB::statement(sprintf('ALTER TABLE "%s" DROP CONSTRAINT IF EXISTS "%s"', $table, self::name($table, $column)));
    }

    /**
     * Throws, naming every value outside the allowed ones, before any constraint is added: the
     * ALTER would fail on them anyway, with a message that names only the first.
     *
     * @param  array<string, list<string>>  $columns  Allowed values keyed by "table.column".
     */
    public static function assertNoStrays(array $columns): void
    {
        $strays = [];

        foreach ($columns as $key => $values) {
            [$table, $column] = explode('.', $key, 2);

            $found = DB::table($table)
                ->whereNotNull($column)
                ->whereNotIn($column, $values)
                ->distinct()
                ->pluck($column);

            if ($found->isNotEmpty()) {
                $strays[] = "{$key} has ".$found->map(fn ($value): string => "\"{$value}\"")->implode(', ');
            }
        }

        if ($strays !== []) {
            throw new RuntimeException(
                'These columns hold values the panel no longer has: '.implode('; ', $strays)
                .'. Change or remove those rows, then run the migrations again.'
            );
        }
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     * @return list<string>
     */
    public static function values(string $enum): array
    {
        return array_map(fn (BackedEnum $case): string => (string) $case->value, $enum::cases());
    }
}
