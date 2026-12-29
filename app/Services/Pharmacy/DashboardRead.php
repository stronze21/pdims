<?php

namespace App\Services\Pharmacy;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;

final class DashboardRead
{
    // Leave capacity for dispensing even when every dashboard query is waiting.
    // A local file lock avoids a round trip to the affected SQL Server.
    public static function attempt(callable $read): bool
    {
        for ($slot = 0; $slot < 2; $slot++) {
            $lock = Cache::store('file')->lock("pharmacy-dashboard-{$slot}", 90);
            if (!$lock->get()) {
                continue;
            }

            try {
                self::run($read);

                return true;
            } catch (PDOException $error) {
                if (!self::isTimeout($error)) {
                    throw $error;
                }

                return false;
            } finally {
                $lock->release();
            }
        }

        return false;
    }

    // Limit dashboard statements without changing timeouts for pharmacy writes.
    public static function run(callable $read, string $connection = 'hospital'): mixed
    {
        $db = DB::connection($connection);
        if ($db->getDriverName() !== 'sqlsrv') {
            return $read();
        }

        $pdo = $db->getReadPdo();
        $attribute = PDO::SQLSRV_ATTR_QUERY_TIMEOUT;
        $previous = $pdo->getAttribute($attribute);
        $pdo->setAttribute($attribute, $previous > 0 ? min($previous, 5) : 5);

        try {
            return $read();
        } finally {
            $pdo->setAttribute($attribute, $previous);
        }
    }

    private static function isTimeout(PDOException $error): bool
    {
        return in_array($error->getCode(), ['HYT00', 'HYT01'], true)
            || in_array($error->errorInfo[1] ?? null, [8645, 1222], true);
    }
}
