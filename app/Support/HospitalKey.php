<?php

namespace App\Support;

/** Keep SQL Server varchar identifiers searchable with Unicode PDO bindings. */
final class HospitalKey
{
    public static function orderPredicate(array $keys)
    {
        if (!$keys) {
            return '1 = 0';
        }
        return 'docointkey IN (' . implode(',', array_map([self::class, 'parameter'], $keys)) . ')';
    }

    public static function parameter($value)
    {
        // Never truncate or transliterate an identifier. Only cast the parameter.
        return is_string($value) && preg_match('/\A[\x20-\x7E]{1,255}\z/', $value)
            ? 'CAST(? AS VARCHAR(255))'
            : '?';
    }
}
