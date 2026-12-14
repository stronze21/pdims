<?php

namespace App\Livewire\Dashboard;

use Carbon\Carbon;
use Livewire\Component;
use Livewire\WithPagination;
use Illuminate\Support\Facades\DB;
use App\Services\Pharmacy\DrugDescription;
use App\Models\Pharmacy\PharmLocation;

class PendingOrders extends Component
{
    use WithPagination;

    public string $date_range = 'today';
    public string $custom_date_from = '';
    public string $custom_date_to = '';
    public string $location_id = 'all';
    public string $search = '';
    public array $location_options = [];

    public function mount()
    {
        $this->date_range = request('date_range', 'today');
        $this->location_id = request('location_id', 'all');
        $this->custom_date_from = request('custom_date_from', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $this->custom_date_to = request('custom_date_to', Carbon::now()->format('Y-m-d'));
        $this->loadLocationOptions();
    }

    public function updatedSearch()
    {
        $this->resetPage();
    }

    public function updatedDateRange()
    {
        $this->resetPage();
    }

    public function updatedLocationId()
    {
        $this->resetPage();
    }

    public function updatedCustomDateFrom() { $this->resetPage(); }
    public function updatedCustomDateTo() { $this->resetPage(); }

    private function loadLocationOptions()
    {
        $this->location_options = PharmLocation::orderBy('description')
            ->get()
            ->map(fn($loc) => ['id' => (string) $loc->id, 'description' => $loc->description])
            ->toArray();
    }

    private function getDateRange(): array
    {
        return match ($this->date_range) {
            'today' => [Carbon::now()->startOfDay(), Carbon::now()->endOfDay()],
            'yesterday' => [Carbon::now()->subDay()->startOfDay(), Carbon::now()->subDay()->endOfDay()],
            'this_week' => [Carbon::now()->startOfWeek(), Carbon::now()->endOfWeek()],
            'last_week' => [Carbon::now()->subWeek()->startOfWeek(), Carbon::now()->subWeek()->endOfWeek()],
            'this_month' => [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()],
            'last_month' => [Carbon::now()->subMonth()->startOfMonth(), Carbon::now()->subMonth()->endOfMonth()],
            'custom' => [Carbon::parse($this->custom_date_from)->startOfDay(), Carbon::parse($this->custom_date_to)->endOfDay()],
            default => [Carbon::now()->startOfDay(), Carbon::now()->endOfDay()],
        };
    }

    public function render()
    {
        $drugDescription = DrugDescription::fromMaster('dm');
        [$dateFrom, $dateTo] = $this->getDateRange();

        $query = DB::connection('hospital')->table('hrxo as rxo')
            ->join('hdmhdr as dm', function ($drug) {
                $drug->on('rxo.dmdcomb', '=', 'dm.dmdcomb')->on('rxo.dmdctr', '=', 'dm.dmdctr');
            })
            ->join('henctr as enctr', 'rxo.enccode', '=', 'enctr.enccode')
            ->join('hperson as pat', 'enctr.hpercode', '=', 'pat.hpercode')
            ->leftJoin('pharm_locations as loc', 'rxo.loc_code', '=', 'loc.id')
            ->selectRaw("rxo.docointkey,
                rxo.enccode,
                {$drugDescription} AS drug_concat,
                rxo.pchrgqty as qty,
                rxo.pchrgup as unit_price,
                rxo.pcchrgamt as total_amount,
                rxo.dodate,
                rxo.estatus,
                rxo.pcchrgcod,
                rxo.loc_code,
                pat.patlast, pat.patfirst, pat.patmiddle,
                enctr.toecode as encounter_type,
                loc.description as location_name");
        \App\Services\Pharmacy\PendingOrderScope::apply(
            $query, $dateFrom, $dateTo->copy()->addDay()->startOfDay(),
            $this->location_id === 'all' ? null : $this->location_id
        );
        if ($this->search) $query->whereRaw("{$drugDescription} LIKE ?", ['%' . $this->search . '%']);
        $records = $query->orderByDesc('rxo.dodate')->orderBy('rxo.docointkey')->simplePaginate(25);

        return view('livewire.dashboard.pending-orders', [
            'records' => $records,
        ])->layout('layouts.app', ['title' => 'Pending/Charged Orders']);
    }
}
