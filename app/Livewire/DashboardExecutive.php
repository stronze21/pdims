<?php

namespace App\Livewire;

use Carbon\Carbon;
use Livewire\Component;
use App\Services\Pharmacy\DashboardOrders;
use App\Services\Pharmacy\DashboardRead;
use App\Services\Pharmacy\StockLevels;
use Illuminate\Support\Facades\DB;
use App\Models\Pharmacy\Drugs\DrugStock;
use App\Models\Pharmacy\Drugs\DrugEmergencyPurchase;
use App\Models\Pharmacy\PharmLocation;
use App\Models\Pharmacy\Prescriptions\PrescriptionQueue;

class DashboardExecutive extends Component
{
    public bool $timedOut = false;
    public string $date_range = 'today';
    public string $custom_date_from = '';
    public string $custom_date_to = '';
    public string $location_id = 'all';

    // Stats
    public int $near_expiry_count = 0;
    public int $expired_count = 0;
    public int $critical_stock_count = 0;
    public int $near_reorder_count = 0;
    public int $total_stock_items = 0;

    // Dispensing stats
    public int $pending_orders = 0;
    public int $charged_orders = 0;
    public int $issued_orders = 0;
    public int $returned_orders = 0;

    // Queue stats
    public int $queue_waiting = 0;
    public int $queue_preparing = 0;
    public int $queue_charging = 0;
    public int $queue_ready = 0;
    public int $queue_dispensed = 0;
    public int $queue_cancelled = 0;
    public int $queue_total = 0;
    public ?float $avg_wait_time = null;
    public ?float $avg_processing_time = null;

    // Emergency purchases
    public int $emergency_purchase_count = 0;
    public float $emergency_purchase_total = 0;

    // Data collections
    public array $top_drugs = [];
    public array $locations = [];
    public array $location_options = [];
    public array $expiring_soon = [];
    public array $dispensing_by_type = [];
    public array $daily_dispensing_chart = [];
    public array $queue_status_chart = [];
    public array $stock_status_chart = [];

    public function mount()
    {
        $this->custom_date_from = Carbon::now()->startOfMonth()->format('Y-m-d');
        $this->custom_date_to = Carbon::now()->format('Y-m-d');

        $this->loadDashboardData();
    }

    public function updatedLocationId()
    {
        $this->loadDashboardData();
    }

    public function updatedDateRange()
    {
        $this->loadDashboardData(true);
    }

    public function updatedCustomDateFrom()
    {
        if ($this->date_range === 'custom') {
            $this->loadDashboardData(true);
        }
    }

    public function updatedCustomDateTo()
    {
        if ($this->date_range === 'custom') {
            $this->loadDashboardData(true);
        }
    }

    public function refreshDashboard()
    {
        $this->loadDashboardData();
    }

    private function loadDateRangeStats(bool $includeChart): void
    {
        [$dateFrom, $dateTo] = $this->getDateRange();

        $this->loadDispensingStats($dateFrom, $dateTo, $includeChart);
        $this->loadEmergencyPurchases($dateFrom, $dateTo);
    }

    public function loadDashboardData(bool $datesOnly = false)
    {
        $datesOnly = $datesOnly && !$this->timedOut;
        $this->timedOut = !DashboardRead::attempt(function () use ($datesOnly) {
            $this->loadDateRangeStats(!$datesOnly);
            if (!$datesOnly) {
                $this->loadInventoryStats();
                $this->loadQueueStats();
                $this->loadLocations();
                $this->loadExpiringSoon();
                $this->buildQueueStatusChart();
                $this->buildStockStatusChart();
            }
        });
    }

    private function isFiltered(): bool
    {
        return $this->location_id !== 'all';
    }

    private function getDateRange(): array
    {
        return match ($this->date_range) {
            'today' => [
                Carbon::now()->startOfDay(),
                Carbon::now()->endOfDay(),
            ],
            'yesterday' => [
                Carbon::now()->subDay()->startOfDay(),
                Carbon::now()->subDay()->endOfDay(),
            ],
            'this_week' => [
                Carbon::now()->startOfWeek(),
                Carbon::now()->endOfWeek(),
            ],
            'last_week' => [
                Carbon::now()->subWeek()->startOfWeek(),
                Carbon::now()->subWeek()->endOfWeek(),
            ],
            'this_month' => [
                Carbon::now()->startOfMonth(),
                Carbon::now()->endOfMonth(),
            ],
            'last_month' => [
                Carbon::now()->subMonth()->startOfMonth(),
                Carbon::now()->subMonth()->endOfMonth(),
            ],
            'custom' => [
                Carbon::parse($this->custom_date_from)->startOfDay(),
                Carbon::parse($this->custom_date_to)->endOfDay(),
            ],
            default => [
                Carbon::now()->startOfDay(),
                Carbon::now()->endOfDay(),
            ],
        };
    }

    private function loadInventoryStats()
    {
        $sixMonthsFromNow = Carbon::now()->addMonths(6)->format('Y-m-d');

        $now = now();
        $counts = DrugStock::where('stock_bal', '>', 0)
            ->when($this->isFiltered(), fn ($q) => $q->where('loc_code', $this->location_id))
            ->selectRaw('COUNT(*) AS items,
                COUNT(CASE WHEN exp_date > ? AND exp_date < ? THEN 1 END) AS near_expiry,
                COUNT(CASE WHEN exp_date <= ? THEN 1 END) AS expired', [$now, $sixMonthsFromNow, $now])
            ->toBase()->first();
        $this->total_stock_items = (int) $counts->items;
        $this->near_expiry_count = (int) $counts->near_expiry;
        $this->expired_count = (int) $counts->expired;

        $levels = StockLevels::fetch($this->location_id);
        $this->critical_stock_count = 0;
        $this->near_reorder_count = 0;
        foreach ($levels as $level) {
            if ($level->status === 'CRITICAL') {
                $this->critical_stock_count = (int) $level->total_drugs;
            } elseif ($level->status === 'NEAR CRITICAL') {
                $this->near_reorder_count = (int) $level->total_drugs;
            }
        }
    }

    private function loadDispensingStats($dateFrom, $dateTo, bool $includeChart)
    {
        $from = $dateFrom->format('Y-m-d H:i:s');
        $to = $dateTo->format('Y-m-d H:i:s');

        $sets = DashboardOrders::fetch($from, $to, $this->location_id, $includeChart);
        $counts = $sets[0][0];
        $this->top_drugs = $sets[1];
        $this->dispensing_by_type = $sets[2];
        if ($includeChart) {
            $this->buildDailyDispensingChart($sets[3]);
        }
        $this->pending_orders = (int) $counts->pending;
        $this->charged_orders = (int) $counts->charged;
        $this->issued_orders = (int) $counts->issued;

        $returnQuery = DB::connection('hospital')->table('hrxoreturn')
            ->whereBetween('returndate', [$from, $to]);
        if ($this->isFiltered()) {
            $returnQuery->where('loc_code', $this->location_id);
        }
        $this->returned_orders = $returnQuery->count();
    }

    private function loadQueueStats()
    {
        $rows = DashboardRead::run(fn () => PrescriptionQueue::query()
            ->where('queued_at', '>=', today())
            ->where('queued_at', '<', today()->addDay())
            ->when($this->isFiltered(), fn ($q) => $q->where('location_code', $this->location_id))
            ->selectRaw("queue_status, COUNT(*) AS items,
                AVG(DATEDIFF(SECOND, queued_at, preparing_at) / 60.0) AS wait_minutes,
                AVG(DATEDIFF(SECOND, preparing_at, dispensed_at) / 60.0) AS processing_minutes")
            ->groupBy('queue_status')->toBase()->get()->keyBy('queue_status'), 'webapp');

        $this->queue_total = $rows->sum('items');
        foreach (['waiting', 'preparing', 'charging', 'ready', 'dispensed', 'cancelled'] as $status) {
            $this->{'queue_'.$status} = (int) ($rows[$status]->items ?? 0);
        }
        $wait = $rows['dispensed']->wait_minutes ?? null;
        $processing = $rows['dispensed']->processing_minutes ?? null;
        $this->avg_wait_time = $wait === null ? null : round($wait, 1);
        $this->avg_processing_time = $processing === null ? null : round($processing, 1);
    }

    private function loadLocations()
    {
        $counts = DrugStock::where('stock_bal', '>', 0)
            ->groupBy('loc_code')->selectRaw('loc_code, COUNT(*) AS items')
            ->toBase()->pluck('items', 'loc_code');
        $locations = PharmLocation::orderBy('description')->get(['id', 'description']);
        $this->location_options = $locations->map(fn ($loc) => [
            'id' => (string) $loc->id, 'description' => $loc->description,
        ])->all();
        $this->locations = $locations->map(fn ($loc) => [
            'id' => $loc->id,
            'description' => $loc->description,
            'stock_items' => (int) ($counts[$loc->id] ?? 0),
        ])->all();
    }

    private function loadExpiringSoon()
    {
        $locFilter = $this->isFiltered() ? "AND pds.loc_code = ?" : "";
        $locParam = $this->isFiltered() ? [$this->location_id] : [];

        $this->expiring_soon = DB::connection('hospital')->select("
            SELECT TOP 10
                pds.drug_concat,
                pds.exp_date,
                SUM(pds.stock_bal) as stock_bal,
                pds.loc_code
            FROM pharm_drug_stocks pds
            WHERE pds.exp_date > GETDATE()
                AND pds.exp_date < DATEADD(MONTH, 6, GETDATE())
                AND pds.stock_bal > 0
                {$locFilter}
            GROUP BY pds.drug_concat, pds.exp_date, pds.loc_code
            ORDER BY pds.exp_date ASC
            OPTION (MAXDOP 1, MAX_GRANT_PERCENT = 1)
        ", $locParam);
    }

    private function loadEmergencyPurchases($dateFrom, $dateTo)
    {
        $from = $dateFrom->format('Y-m-d H:i:s');
        $to = $dateTo->format('Y-m-d H:i:s');

        $totals = DrugEmergencyPurchase::whereBetween('purchase_date', [$from, $to])
            ->when($this->isFiltered(), fn ($q) => $q->where('pharm_location_id', $this->location_id))
            ->selectRaw('COUNT(*) AS purchases, SUM(total_amount) AS amount')->toBase()->first();

        $this->emergency_purchase_count = (int) $totals->purchases;
        $this->emergency_purchase_total = (float) $totals->amount;
    }

    private function buildDailyDispensingChart(array $results)
    {
        $labels = [];
        $orderCounts = [];
        $qtys = [];

        foreach ($results as $row) {
            $labels[] = Carbon::parse($row->dispense_date)->format('M d');
            $orderCounts[] = (int) $row->order_count;
            $qtys[] = (float) $row->total_qty;
        }

        $this->daily_dispensing_chart = [
            'labels' => $labels,
            'orders' => $orderCounts,
            'quantities' => $qtys,
        ];
    }

    private function buildQueueStatusChart()
    {
        $this->queue_status_chart = [
            'labels' => ['Waiting', 'Preparing', 'Charging', 'Ready', 'Dispensed', 'Cancelled'],
            'data' => [
                $this->queue_waiting,
                $this->queue_preparing,
                $this->queue_charging,
                $this->queue_ready,
                $this->queue_dispensed,
                $this->queue_cancelled,
            ],
            'colors' => ['#FBBD23', '#3ABFF8', '#6366F1', '#36D399', '#A6ADBB', '#F87272'],
        ];
    }

    private function buildStockStatusChart()
    {
        $goodStock = $this->total_stock_items - $this->near_expiry_count - $this->expired_count;

        $this->stock_status_chart = [
            'labels' => ['Good Stock', 'Near Expiry', 'Expired'],
            'data' => [max(0, $goodStock), $this->near_expiry_count, $this->expired_count],
            'colors' => ['#36D399', '#FBBD23', '#F87272'],
        ];
    }

    public function render()
    {
        return view($this->timedOut ? 'livewire.dashboard.timeout' : 'livewire.dashboard-executive', ['retryAction' => 'refreshDashboard'])
            ->layout('layouts.app', ['title' => 'Executive Dashboard']);
    }
}
