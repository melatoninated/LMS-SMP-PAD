<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Cached column-existence checks.
 *
 * Production migrations are run manually after a deploy, so code that relies on
 * newly added columns must keep working (by ignoring those columns) until the
 * migration has been applied.
 */
class SchemaColumns
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function has(string $table, string $column): bool
    {
        $key = "{$table}.{$column}";

        if (! array_key_exists($key, self::$cache)) {
            try {
                self::$cache[$key] = Schema::hasColumn($table, $column);
            } catch (Throwable) {
                self::$cache[$key] = false;
            }
        }

        return self::$cache[$key];
    }

    /**
     * Drop the given optional keys from $data when their column does not exist yet.
     */
    public static function filter(string $table, array $data, array $optionalColumns): array
    {
        foreach ($optionalColumns as $column) {
            if (array_key_exists($column, $data) && ! self::has($table, $column)) {
                unset($data[$column]);
            }
        }

        return $data;
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
