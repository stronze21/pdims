<?php

namespace App\Services\Pharmacy;

use Illuminate\Support\Facades\DB;

final class StockLevels
{
    public static function fetch(string $location, ?string $status = null, string $search = ''): array
    {
        $filters = [];
        $params = [];
        if ($location !== 'all') {
            $filters[] = 'loc_code = ?';
            $params[] = $location;
        }
        if ($search !== '') {
            $filters[] = 'drug_concat LIKE ?';
            $params[] = '%'.$search.'%';
        }
        $where = $filters ? 'WHERE '.implode(' AND ', $filters) : '';
        $cardLocation = '';
        if ($location !== 'all') {
            $cardLocation = 'AND loc_code = ?';
            $params[] = $location;
        }

        // The summary pools locations. The drill-down classifies each location separately.
        $group = $status === null ? '' : ', stock.loc_code';
        $result = 'SELECT status, COUNT(*) AS total_drugs FROM Classified GROUP BY status';
        if ($status !== null) {
            $params[] = $status;
            $result = 'SELECT c.*, loc.description AS location_name
                FROM Classified c LEFT JOIN pharm_locations loc ON c.loc_code = loc.id
                WHERE c.status = ? ORDER BY c.stock_bal ASC';
        }

        // Collapse both sides before joining. Weight the average by issuance rows,
        // not by lots or by the number of product keys sharing a description.
        return DB::connection('hospital')->select("
            ;WITH StockKeys AS (
                SELECT drug_concat, loc_code, dmdcomb, dmdctr, SUM(stock_bal) AS balance
                FROM pharm_drug_stocks
                {$where}
                GROUP BY drug_concat, loc_code, dmdcomb, dmdctr
            ), Issues AS (
                SELECT loc_code, dmdcomb, dmdctr, SUM(iss) AS issued, COUNT_BIG(*) AS entries
                FROM pharm_drug_stock_cards
                WHERE iss > 0 AND stock_date BETWEEN DATEADD(DAY, -30, GETDATE()) AND GETDATE()
                    {$cardLocation}
                GROUP BY loc_code, dmdcomb, dmdctr
            ), DrugAgg AS (
                SELECT stock.drug_concat {$group}, SUM(stock.balance) AS stock_bal,
                    ROUND(SUM(i.issued) / NULLIF(SUM(i.entries), 0), 0) AS avg_iss
                FROM StockKeys stock
                LEFT JOIN Issues i ON i.dmdcomb = stock.dmdcomb AND i.dmdctr = stock.dmdctr
                    AND i.loc_code = stock.loc_code
                GROUP BY stock.drug_concat {$group}
            ), Classified AS (
                SELECT *, ROUND(avg_iss * 1.5, 0) AS reorder_level,
                    CASE
                        WHEN stock_bal <= ROUND(avg_iss * 1.5 * 0.3, 0) THEN 'NEAR CRITICAL'
                        WHEN stock_bal < ROUND(avg_iss * 1.5, 0) THEN 'CRITICAL'
                        ELSE 'NORMAL'
                    END AS status
                FROM DrugAgg
            )
            {$result}
            OPTION (MAXDOP 1, MAX_GRANT_PERCENT = 1)
        ", $params);
    }
}
