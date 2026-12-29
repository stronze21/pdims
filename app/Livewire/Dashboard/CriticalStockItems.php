<?php

namespace App\Livewire\Dashboard;

use Livewire\Component;
use App\Services\Pharmacy\DashboardRead;
use App\Services\Pharmacy\StockLevels;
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
    }

    public function render()
    {
        $records = collect();
        $loaded = DashboardRead::attempt(function () use (&$records) {
            if (!$this->location_options) {
                $this->location_options = PharmLocation::orderBy('description')
                    ->get(['id', 'description'])
                    ->map(fn ($loc) => ['id' => (string) $loc->id, 'description' => $loc->description])
                    ->all();
            }

            $status = $this->stock_type === 'near_reorder' ? 'NEAR CRITICAL' : 'CRITICAL';
            $records = collect(StockLevels::fetch($this->location_id, $status, $this->search));
        });

        if (!$loaded) {
            return view('livewire.dashboard.timeout')->layout('layouts.app', ['title' => 'Stock levels']);
        }

        $title = $this->stock_type === 'near_reorder' ? 'Near Reorder Level Items' : 'Critical Stock Items';

        return view('livewire.dashboard.critical-stock-items', [
            'records' => $records,
            'pageTitle' => $title,
        ])->layout('layouts.app', ['title' => $title]);
    }
}
