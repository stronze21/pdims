<?php

namespace App\Services\Pharmacy;

use Illuminate\Support\Facades\DB;

final class DashboardOrders
{
    public static function fetch(string $from, string $to, string $location, bool $includeChart): array
    {
        $params = [$from, $to];
        $locationFilter = '';
        if ($location !== 'all') {
            $locationFilter = 'AND loc_code = ?';
            $params[] = $location;
        }

        // The rolling chart is independent of the selected reporting period.
        $chartFilter = $includeChart ? "OR (dodate >= @week AND estatus = 'S' AND qtyissued > 0)" : '';
        $chart = $includeChart ? "
            SELECT CAST(dodate AS date) AS dispense_date, COUNT(*) AS order_count,
                SUM(qtyissued) AS total_qty
            FROM #DashboardOrders
            WHERE dodate >= @week AND estatus = 'S' AND qtyissued > 0
            GROUP BY CAST(dodate AS date)
            ORDER BY dispense_date
            OPTION (MAXDOP 1, MAX_GRANT_PERCENT = 1);
        " : '';

        // Materialize just the relevant columns once in a batch-local temp table.
        // Group pending slips including NULL, but count issued and charged rows individually.
        return DB::connection('hospital')->selectResultSets("
            SET NOCOUNT ON;
            DECLARE @start datetime = ?, @finish datetime = ?, @week datetime = DATEADD(DAY, -7, GETDATE());
            SELECT dodate, estatus, pcchrgcod, dmdcomb, dmdctr, enccode, qtyissued
            INTO #DashboardOrders
            FROM hrxo
            WHERE ((dodate BETWEEN @start AND @finish AND estatus IN ('U','P','S')) {$chartFilter})
                {$locationFilter}
            OPTION (RECOMPILE, MAXDOP 1);
            SET NOCOUNT OFF;

            SELECT COUNT(CASE WHEN pending = 1 THEN 1 END) AS pending,
                SUM(charged) AS charged, SUM(issued) AS issued
            FROM (
                SELECT pcchrgcod,
                    MAX(CASE WHEN estatus IN ('U','P') OR pcchrgcod IS NULL OR pcchrgcod = '' THEN 1 ELSE 0 END) AS pending,
                    COUNT(CASE WHEN estatus = 'P' THEN 1 END) AS charged,
                    COUNT(CASE WHEN estatus = 'S' THEN 1 END) AS issued
                FROM #DashboardOrders
                WHERE dodate BETWEEN @start AND @finish
                GROUP BY pcchrgcod
            ) slips
            OPTION (MAXDOP 1, MAX_GRANT_PERCENT = 1);

            SELECT TOP 10 dm.drug_concat, SUM(rxo.qtyissued) AS total_issued,
                COUNT(DISTINCT rxo.enccode) AS encounter_count
            FROM #DashboardOrders rxo
            INNER JOIN hdmhdr dm ON rxo.dmdcomb = dm.dmdcomb AND rxo.dmdctr = dm.dmdctr
            WHERE rxo.estatus = 'S' AND rxo.qtyissued > 0 AND rxo.dodate BETWEEN @start AND @finish
            GROUP BY dm.drug_concat
            ORDER BY total_issued DESC
            OPTION (MAXDOP 1, MAX_GRANT_PERCENT = 1);

            SELECT e.toecode AS encounter_type, COUNT(*) AS encounter_count, SUM(rxo.qty) AS total_qty
            FROM (
                SELECT enccode, SUM(qtyissued) AS qty
                FROM #DashboardOrders
                WHERE estatus = 'S' AND qtyissued > 0 AND dodate BETWEEN @start AND @finish
                GROUP BY enccode
            ) rxo
            INNER JOIN henctr e ON e.enccode = rxo.enccode
            GROUP BY e.toecode
            ORDER BY total_qty DESC
            OPTION (MAXDOP 1, MAX_GRANT_PERCENT = 1);

            {$chart}
            DROP TABLE #DashboardOrders;
        ", $params);
    }
}
