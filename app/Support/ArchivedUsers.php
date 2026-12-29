<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Presentation policy only. Historical joins and accounting keep their original user IDs. */
final class ArchivedUsers
{
    public const LABEL = 'همکار سابق';

    /** @return list<int> */
    public static function ids(): array
    {
        return config('personnel.archived_user_ids', []);
    }

    public static function contains(int|string|null $id): bool
    {
        return $id !== null && in_array((int) $id, self::ids(), true);
    }

    public static function display(int|string|null $id, ?string $name): ?string
    {
        return self::contains($id) ? self::LABEL : $name;
    }

    public static function isWebRead(): bool
    {
        return app()->bound('request') && request()->isMethodSafe()
            && (! app()->runningInConsole() || app()->runningUnitTests() || request()->route() !== null);
    }

    /** Read model for reports that join users more than once, including recipient searches. */
    public static function names(): Builder
    {
        return DB::table('users')->select('id')->selectRaw(self::nameSql('id', 'name').' as name');
    }

    /** Use column names from code only, never user-supplied SQL. */
    public static function nameSql(string $idColumn, string $nameColumn): string
    {
        foreach ([$idColumn, $nameColumn] as $column) {
            if (! preg_match('/\A[a-zA-Z_]\w*(?:\.[a-zA-Z_]\w*)?\z/', $column)) {
                throw new InvalidArgumentException('Expected a user ID or name column.');
            }
        }
        $ids = implode(',', array_map('intval', self::ids()));

        return $ids === '' ? $nameColumn
            : "CASE WHEN {$idColumn} IN ({$ids}) THEN '".self::LABEL."' ELSE {$nameColumn} END";
    }
}
