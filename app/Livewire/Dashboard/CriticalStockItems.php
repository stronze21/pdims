<?php

namespace App\Livewire\Dashboard;

use Livewire\Component;
use Illuminate\Support\Facades\DB;
use App\Models\Pharmacy\PharmLocation;

class CriticalStockItems extends Component
{
    public string $location_id = 'all';
    public string $search = '';
    public string $stock_type = 'critical'; // 'critical' or 'near_reorder'
    public array $location_options = [];

    public function mount()
    {
        $this->location_id = request('location_id', 'all');
        $this->stock_type = request('type', 'critical');
        $this->loadLocationOptions();
    }


    private function loadLocationOptions()
    {
        $this->location_options = PharmLocation::orderBy('description')
            ->get()
            ->map(fn($loc) => ['id' => (string) $loc->id, 'description' => $loc->description])
            ->toArray();
    }

    public function render()
    {
        $locFilter = $this->location_id !== 'all' ? "WHERE pds.loc_code = ?" : "";
        $locParam = $this->location_id !== 'all' ? [$this->location_id] : [];

        $statusFilter = $this->stock_type === 'near_reorder' ? 'NEAR CRITICAL' : 'CRITICAL';

        if ($this->search !== '') {
            $locFilter .= ($locFilter === '' ? 'WHERE ' : ' AND ') . 'pds.drug_concat LIKE ?';
            $locParam[] = '%' . $this->search . '%';
        }

        $records = collect(DB::connection('hospital')->select("
            ;WITH StockKeys AS (
                SELECT pds.drug_concat, pds.loc_code, pds.dmdcomb, pds.dmdctr,
                    SUM(SUM(pds.stock_bal)) OVER (PARTITION BY pds.drug_concat, pds.loc_code) AS stock_bal
                FROM pharm_drug_stocks pds
                {$locFilter}
                GROUP BY pds.drug_concat, pds.loc_code, pds.dmdcomb, pds.dmdctr
            ), DrugAgg AS (
                SELECT stock.drug_concat, stock.loc_code, MAX(stock.stock_bal) AS stock_bal,
                    ROUND(AVG(card.iss), 0) AS avg_iss
                FROM StockKeys stock
                LEFT JOIN pharm_drug_stock_cards card
                    ON card.dmdcomb = stock.dmdcomb AND card.dmdctr = stock.dmdctr
                    AND card.loc_code = stock.loc_code AND card.iss > 0
                    AND card.stock_date BETWEEN DATEADD(DAY, -30, GETDATE()) AND GETDATE()
                GROUP BY stock.drug_concat, stock.loc_code
            ), Classified AS (
                SELECT drug_concat, loc_code, stock_bal, avg_iss,
                    ROUND(avg_iss * 1.5, 0) AS reorder_level,
                    CASE
                        WHEN stock_bal <= ROUND(avg_iss * 1.5 * 0.3, 0) THEN 'NEAR CRITICAL'
                        WHEN (ROUND(avg_iss * 1.5, 0) - stock_bal) > 0 THEN 'CRITICAL'
                        ELSE 'NORMAL'
                    END AS status
                FROM DrugAgg
            )
            SELECT c.*, loc.description AS location_name
            FROM Classified c
            LEFT JOIN pharm_locations loc ON c.loc_code = loc.id
            WHERE c.status = ?
            ORDER BY c.stock_bal ASC
        ", array_merge($locParam, [$statusFilter])));

        $title = $this->stock_type === 'near_reorder' ? 'Near Reorder Level Items' : 'Critical Stock Items';

        return view('livewire.dashboard.critical-stock-items', [
            'records' => $records,
            'pageTitle' => $title,
        ])->layout('layouts.app', ['title' => $title]);
    }
}
