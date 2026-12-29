<?php

namespace App\Livewire\Pharmacy\Dispensing;

use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Mary\Traits\Toast;

use App\Models\Pharmacy\Drug;
use App\Models\Pharmacy\Dispensing\DrugOrder;
use App\Models\Pharmacy\Dispensing\DrugOrderReturn;
use App\Models\Pharmacy\Dispensing\OrderChargeCode;
use App\Models\Pharmacy\Drugs\DrugStock;
use App\Models\Pharmacy\Drugs\DrugStockCard;
use App\Models\Pharmacy\Drugs\DrugStockIssue;
use App\Models\Pharmacy\Drugs\DrugStockLog;
use App\Models\Pharmacy\Prescriptions\PrescriptionQueue;
use App\Models\Record\Encounters\EncounterLog;
use App\Models\Record\Patients\Patient;
use App\Models\Record\Prescriptions\Prescription;
use App\Models\Record\Prescriptions\PrescriptionData;
use App\Services\Pharmacy\DrugEquivalenceService;
use App\Services\Pharmacy\DrugDescription;
use App\Services\Pharmacy\OpdIssuanceClinics;
use App\Services\Pharmacy\UdddsService;
use App\Models\Record\Prescriptions\PrescriptionDataIssued;
use App\Models\Hospital\Ward;
use App\Models\References\ChargeCode;
use App\Services\Pharmacy\PrescriptionReactivationService;
use App\Services\Pharmacy\PrescriptionQueueService;

class DispensingEncounter extends Component
{
    use \App\Support\HasDispensingClaim;
    use Toast;

    public $rx_order_type = 'BASIC';
    public $uddds_start_date, $uddds_end_date;
    public $uddds_interval_days = 1;
    public $uddds_choice = '1';
    public $udddsOrderKey;
    public $udddsModalOpen = false;

    public function updatedRxOrderType($value): void
    {
        if ($value !== 'BASIC') {
            $this->uddds_start_date = $this->uddds_end_date = null;
            $this->uddds_choice = '1';
            $this->uddds_interval_days = 1;
        }
    }

    private function udddsFields($prescriptionId = null): array
    {
        if ($this->toecode !== 'ADM') return [];
        $days = $this->uddds_choice === 'custom' ? $this->uddds_interval_days : $this->uddds_choice;
        $result = app(UdddsService::class)->newOrderUdddsFields($this->rx_order_type, $this->uddds_start_date, $this->uddds_end_date, $days);
        if (!$result['ok']) {
            throw \Illuminate\Validation\ValidationException::withMessages([$result['field'] ?? 'uddds_interval_days' => $result['message']]);
        }
        if ($prescriptionId && ($this->uddds_start_date || $this->uddds_end_date)) {
            $prescription = PrescriptionData::find($prescriptionId);
            if ($prescription && !app(UdddsService::class)->isBasic($prescription->order_type)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['rx_order_type' => 'UDDDS applies to Basic (standing) prescriptions only.']);
            }
        }
        return $result['fields'];
    }

    public function openUdddsEnrollment($key): void
    {
        $order = DrugOrder::where('enccode', $this->decryptEnccode())->where('docointkey', $key)->first();
        if (!$order || $this->toecode !== 'ADM' || !$this->can_add_items || !empty($order->uddds_source_docointkey)) return;
        if ($order->is_uddds) { $this->error('Remove the active UDDDS enrollment before enrolling again.'); return; }
        $this->rx_order_type = app(UdddsService::class)->normalizeOrderType($order->order_type);
        $this->udddsOrderKey = $key;
        $this->uddds_start_date = now('Asia/Manila')->toDateString();
        $this->uddds_end_date = null;
        $this->uddds_choice = '1';
        $this->uddds_interval_days = 1;
        $this->udddsModalOpen = true;
    }

    public function saveUdddsEnrollment(): void
    {
        if (!$this->requireDispensingClaim()) return;
        $order = DrugOrder::where('enccode', $this->decryptEnccode())->where('docointkey', $this->udddsOrderKey)->first();
        if (!$order || $this->toecode !== 'ADM' || !$this->can_add_items) return;
        $days = $this->uddds_choice === 'custom' ? $this->uddds_interval_days : $this->uddds_choice;
        $result = app(UdddsService::class)->enrollSingleOrder($order->docointkey, $this->rx_order_type, $this->uddds_start_date, $this->uddds_end_date, $days);
        if (!$result['ok']) { $this->error($result['message']); return; }
        $this->udddsModalOpen = false;
        $this->uddds_start_date = $this->uddds_end_date = null;
        $this->uddds_choice = '1';
        $this->success($result['message']);
    }

    public function removeUdddsEnrollment($key): void
    {
        if (!$this->requireDispensingClaim()) return;
        $order = DrugOrder::where('enccode', $this->decryptEnccode())->where('docointkey', $key)->first();
        if (!$order || $this->toecode !== 'ADM' || !$this->can_add_items || !empty($order->uddds_source_docointkey)) return;
        $result = app(UdddsService::class)->removeFromUddds($key);
        $this->success($result['message']);
    }

    public function getListeners()
    {
        $locationCode = auth()->user()->pharm_location_id;

        return [
            "echo:pharmacy.location.{$locationCode},.queue.status.changed" => 'handleQueueStatusChanged',
            "echo:pharmacy.location.{$locationCode},.queue.called" => 'handleQueueCalled',
        ];
    }

    public function handleQueueStatusChanged($event)
    {
        if ($this->queueId && $event['queue_id'] == $this->queueId) {
            $this->refreshQueueStatus();
        }
        $this->loadQueueList();
    }

    public function handleQueueCalled($event)
    {
        $this->loadQueueList();
    }

    // Queue Integration
    public $queueId = null;
    #[Locked]
    public string $queueClinicFilter = '';

    #[Locked]
    public ?int $queueWindow = null;

    #[Locked]
    public ?string $queueDate = null;
    public $currentQueueNumber = null;
    public $currentQueueStatus = null;
    public $queueChargeSlipNo = null;
    public $showQueuePanel = false;
    public $queueList = [];
    public $chargedQueues = [];
    public $chargedEncounters = [];

    // Patient / Encounter
    public $enccode, $code, $encdate, $hpercode, $toecode, $mssikey, $tacode;
    public $patlast, $patfirst, $patmiddle;
    public $diagtext, $wardname, $rmname, $billstat;
    public $location_id;
    public $hasEncounter = false;
    public $can_add_items = false;
    public $is_walkin_linked_encounter = false;
    public $resolved_walkin_enccode = null;
    protected $encounter = [];

    // Drug Search & Filter
    public $generic = '';
    public string $stockSearchMode = 'text';
    public string $stockSearchPrescriptionLabel = '';
    public int $stockSearchGroupMemberCount = 0;
    public $charge_code_filter = [];
    public $charges;
    public $stocksDisplayCount = 50;

    // Order Management
    public $selected_items = [];
    public $order_qty, $unit_price, $return_qty, $docointkey;
    public $remarks;
    public $tag;

    // Issue Type Flags
    public $ems = false, $maip = false, $wholesale = false, $caf = false;
    public $konsulta = false, $pcso = false, $phic = false;
    public $pay = false, $service = false, $doh_free = false;
    public $is_ris = false, $bnb = false;
    public $type, $deptcode;

    #[Locked]
    public ?string $prescriptionClinicCode = null;

    // Stock Item Selection
    public $item_id, $item_chrgcode, $item_dmdcomb, $item_dmdctr;
    public $item_loc_code, $item_dmdprdte, $item_exp_date, $item_stock_bal, $item_drug_concat;

    // Prescriptions
    public $active_prescription = [], $extra_prescriptions = [];
    public $active_prescription_all = [], $extra_prescriptions_all = [];
    public $rx_id, $rx_dmdcomb, $rx_dmdctr, $empid, $rx_charge_code;
    public $rx_available_charges = [];
    public $matched_prescription_data = [];
    public $selected_prescription_data = null;

    // Remarks Edit
    public $selected_remarks, $new_remarks;

    // Deactivate Rx
    public $adttl_remarks;

    // Print Prescriptions
    public $showPrintModal = false;
    public $printItems = [];
    public $printSelectedItems = [];
    public $printIncludeInactive = false;
    public $printDeductIssued = true;

    // Modal States
    public $showAddItemModal = false;
    public $showPrescribedItemModal = false;
    public $showUpdateQtyModal = false;
    public $showReturnModal = false;
    public $showRemarksModal = false;
    public $showDeactivateRxModal = false;
    public $showSummaryModal = false;
    public $showIssueModal = false;
    public $showPrescriptionListModal = false;
    public $showEncounterSelectorModal = false;

    // Encounter / Prescription Selector
    public $patient_encounters = [];
    public $selected_encounter_code = null;
    public $selected_encounter_prescriptions = [];
    public $selected_encounter_orders = [];
    public $encounter_area_filter = 'all';
    public $encounter_detail_tab = 'prescriptions';

    // Patient Search (within encounter selector)
    public $selector_search_hpercode = '';
    public $selector_search_lastname = '';
    public $selector_search_firstname = '';
    public $selector_patient_results = [];
    public $selector_selected_hpercode = null;
    public $selector_patient_name = null;

    // Rx/Orders Browsing (area-based)
    public $selector_mode = 'patient'; // 'patient' or 'rx_orders'
    public $rx_browse_area = 'opd'; // 'opd', 'ward', 'er'
    public $rx_browse_date;
    public $rx_browse_search = '';
    public $rx_browse_tag_filter = 'all'; // 'all', 'basic', 'g24', 'or'
    public $rx_browse_results = [];
    public $rx_browse_wardcode = '';

    public function mount($enccode = null)
    {
        $clinic = request()->query('clinic');
        $this->queueClinicFilter = is_string($clinic) && strlen($clinic) <= 20 ? $clinic : '';
        $window = request()->integer('window');
        $this->queueWindow = $window >= 1 && $window <= 10 ? $window : null;
        $date = request()->query('queue_date');
        if (is_string($date) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->queueDate = $date;
        }

        $this->location_id = auth()->user()->pharm_location_id;
        $this->rx_browse_date = date('Y-m-d');

        if (!$this->charges) {
            $this->charges = ChargeCode::where('bentypcod', 'DRUME')
                ->where('chrgstat', 'A')
                ->whereIn('chrgcode', app('chargetable'))
                ->get();
        }

        // Load queue context if passed via query string
        $requestQueueId = request()->query('queue_id');
        if ($requestQueueId) {
            $this->loadQueueContext($requestQueueId);
        }

        // Always load queue list for the queue controller bar
        $this->loadQueueList();

        if (!$enccode) {
            $this->hasEncounter = false;
            // Show queue panel by default in empty state
            $this->showQueuePanel = true;
            return;
        }

        $this->enccode = $enccode;
        $this->hasEncounter = true;

        $decrypted = $this->decryptEnccode();

        // Auto-detect queue by enccode if no queue_id was passed
        if (!$this->queueId) {
            $this->autoDetectQueueByEnccode($decrypted);
        }

        $encounter = collect(DB::connection('hospital')->select("SELECT TOP 1 enctr.hpercode, enctr.toecode,
                                                COALESCE(NULLIF(LTRIM(RTRIM(CASE
                                                    WHEN enctr.toecode IN ('ADM', 'OPDAD', 'ERADM') THEN accommodation_adm.tacode
                                                    WHEN enctr.toecode = 'ER' THEN accommodation_er.tacode
                                                    WHEN enctr.toecode = 'OPD' THEN accommodation_opd.tacode
                                                END)), ''), enctr.tacode) AS tacode, enctr.enccode, enctr.encdate, diag.diagtext,
                                                pat.patlast, pat.patfirst, pat.patmiddle,
                                                mss.mssikey, ward.wardname, room.rmname, track.billstat
                                FROM henctr as enctr
                                LEFT JOIN hadmlog as accommodation_adm ON enctr.enccode = accommodation_adm.enccode
                                LEFT JOIN herlog as accommodation_er ON enctr.enccode = accommodation_er.enccode
                                LEFT JOIN hopdlog as accommodation_opd ON enctr.enccode = accommodation_opd.enccode
                                LEFT JOIN hactrack as track ON enctr.enccode = track.enccode
                                LEFT JOIN hencdiag as diag ON enctr.enccode = diag.enccode
                                INNER JOIN hperson as pat ON enctr.hpercode = pat.hpercode
                                LEFT JOIN hpatmss as mss ON enctr.enccode = mss.enccode
                                LEFT JOIN hpatroom as patroom ON enctr.enccode = patroom.enccode
                                LEFT JOIN hward as ward ON patroom.wardcode = ward.wardcode
                                LEFT JOIN hroom as room ON patroom.rmintkey = room.rmintkey
                                WHERE enctr.enccode = '" . $decrypted . "'
                                ORDER BY patroom.hprdate DESC
                                "))->first();

        $this->loadPrescriptions($decrypted, $encounter);

        if (!$this->hpercode) {
            $this->hpercode = $encounter->hpercode;
            $this->toecode = $encounter->toecode;
        }

        $this->mssikey = $encounter->mssikey;
        $this->tacode = $encounter->tacode;
        $this->encounter = $encounter;
        $this->code = $encounter->enccode;
        $this->encdate = $encounter->encdate;
        $this->diagtext = $encounter->diagtext;
        $this->patlast = $encounter->patlast;
        $this->patfirst = $encounter->patfirst;
        $this->patmiddle = $encounter->patmiddle;
        $this->wardname = $encounter->wardname;
        $this->rmname = $encounter->rmname;
        $this->billstat = $encounter->billstat;
        $this->can_add_items = true;
        $this->is_walkin_linked_encounter = $this->shouldUseWalkInLinkedProcess($decrypted, $encounter->toecode, $encounter->billstat);
        $this->resolved_walkin_enccode = $this->is_walkin_linked_encounter ? $this->getLatestWalkInEncounter() : null;
        $this->startDispensingClaim();
    }

    private function clinicalCheck(): array
    {
        if (! $this->hasEncounter || ! auth()->user()?->can('view-drug-clinical')) {
            return [];
        }
        $selected = [];
        if ($this->showAddItemModal && $this->item_dmdcomb !== null && $this->item_dmdctr !== null) {
            $selected[] = ['dmdcomb' => (string) $this->item_dmdcomb, 'dmdctr' => (string) $this->item_dmdctr, 'uncertain' => false];
        }
        if ($this->showPrescribedItemModal && $this->rx_dmdcomb !== null && $this->rx_dmdctr !== null) {
            $selected[] = ['dmdcomb' => (string) $this->rx_dmdcomb, 'dmdctr' => (string) $this->rx_dmdctr, 'uncertain' => false];
        }
        return app(\App\Services\Pharmacy\DrugClinicalService::class)->checkEncounter($this->decryptEnccode(), $selected);
    }

    public function openSummary(): void
    {
        $this->showSummaryModal = true;
    }

    public function openPrescriptionList(): void
    {
        $this->showPrescriptionListModal = true;
    }

    /** Livewire restores model IDs; batch the relations needed by actions and rows. */
    protected function loadDispensingPrescriptionRelations(bool $includeHistory = false): void
    {
        $relations = [
            'active_prescription' => ['data_active.dm', 'data_active.employee'],
            'active_prescription_all' => ['data.dm', 'data.employee'],
            'extra_prescriptions' => ['data_active.dm', 'data_active.employee', 'employee'],
            'extra_prescriptions_all' => ['data.dm', 'data.employee', 'employee'],
        ];
        foreach ($relations as $property => $paths) {
            if (! $includeHistory && str_ends_with($property, '_all')) {
                continue;
            }
            if ($this->{$property} instanceof \Illuminate\Database\Eloquent\Collection) {
                $this->{$property}->loadMissing($paths);
            }
        }
    }

    #[Layout('layouts.dispensing')]
    public function render()
    {
        if (!$this->hasEncounter) {
            return view('livewire.pharmacy.dispensing.dispensing-encounter', [
                'orders' => [],
                'stocks' => [],
                'departments' => [],
                'summaries' => [],
            ]);
        }

        $this->loadDispensingPrescriptionRelations($this->showPrescriptionListModal);

        $enccode = $this->decryptEnccode();

        $orders = $this->fetchOrders($enccode);

        $stocks = $this->fetchStocks();

        $summaries = $this->showSummaryModal ? DB::connection('hospital')->select("
            SELECT drug_concat, SUM(qtyissued) qty_issued, MAX(dodtepost) last_issue
                FROM hrxo
            JOIN hdmhdr ON hrxo.dmdcomb = hdmhdr.dmdcomb AND hrxo.dmdctr = hdmhdr.dmdctr
                WHERE (enccode = '" . $enccode . "' OR original_enccode = '" . $enccode . "') AND estatus = 'S'
            GROUP BY drug_concat
        ") : [];

        $departments = match (true) {
            ! $this->showIssueModal => [],
            $this->toecode === 'OPD' => app(OpdIssuanceClinics::class)->options($this->prescriptionClinicCode),
            default => DB::connection('hospital')->select("SELECT deptcode, deptname FROM hdept WHERE deptstat = 'A'"),
        };

        $clinicalCheck = $this->showPrescribedItemModal && $this->rx_dmdcomb !== null && $this->rx_dmdctr !== null
            ? $this->clinicalCheck()
            : [];
        $udddsReady = $this->toecode === 'ADM' && UdddsService::hasHrxoColumns();
        return view('livewire.pharmacy.dispensing.dispensing-encounter', compact(
            'orders',
            'udddsReady',
            'clinicalCheck',
            'stocks',
            'departments',
            'summaries',
        ));
    }

    public function selectStock($id, $chrgcode, $dmdcomb, $dmdctr, $loc_code, $dmdprdte, $exp_date, $stock_bal, $unit_price, $drug_concat)
    {
        $previousSchedule = [$this->rx_order_type, $this->uddds_choice];
        $this->loadDispensingPrescriptionRelations();
        $this->uddds_start_date = $this->uddds_end_date = null;
        $this->uddds_choice = '1';
        $this->uddds_interval_days = 1;

        $this->item_id = $id;
        $this->item_chrgcode = $chrgcode;
        $this->item_dmdcomb = $dmdcomb;
        $this->item_dmdctr = $dmdctr;
        $this->item_loc_code = $loc_code;
        $this->item_dmdprdte = $dmdprdte;
        $this->item_exp_date = $exp_date;
        $this->item_stock_bal = $stock_bal;
        $this->unit_price = $unit_price;
        $this->item_drug_concat = $drug_concat;
        $this->matched_prescription_data = $this->findMatchingPrescriptionData($dmdcomb, $dmdctr, $drug_concat);
        $this->rx_order_type = app(UdddsService::class)->normalizeOrderType($this->matched_prescription_data['order_type'] ?? 'BASIC');

        $this->showAddItemModal = true;

        // Alpine reads the updated snapshot directly. Only schedule markup and errors need Blade.
        if (! $this->getErrorBag()->any()
            && ($this->toecode !== 'ADM' || $previousSchedule === [$this->rx_order_type, $this->uddds_choice])) {
            $this->skipRender();
        }
    }

    public function openUpdateQtyModal($docointkey, $qty, $unitPrice)
    {
        $this->docointkey = $docointkey;
        $this->order_qty = $qty;
        $this->unit_price = $unitPrice;
        $this->showUpdateQtyModal = true;
    }

    public function openReturnModal($docointkey, $unitPrice)
    {
        $this->reset('return_qty');
        $this->resetValidation();
        $this->docointkey = $docointkey;
        $this->unit_price = $unitPrice;
        $this->showReturnModal = true;
    }

    public function openRemarksModal($docointkey, $remarks)
    {
        $this->selected_remarks = $docointkey;
        $this->new_remarks = $remarks;
        $this->showRemarksModal = true;
    }

    public function closeReturnModal()
    {
        $this->showReturnModal = false;
        $this->reset('return_qty');
        $this->resetValidation();
    }

    public function closeRemarksModal()
    {
        $this->showRemarksModal = false;
        $this->reset('selected_remarks', 'new_remarks');
        $this->resetValidation();
    }

    public function openPrescribedItemModal($rxId, $dmdcomb, $dmdctr, $empid, $qty)
    {
        $this->uddds_start_date = $this->uddds_end_date = null;
        $this->uddds_choice = '1';
        $this->uddds_interval_days = 1;

        $this->rx_id = $rxId;
        $this->rx_dmdcomb = $dmdcomb;
        $this->rx_dmdctr = $dmdctr;
        $this->empid = $empid;
        $this->order_qty = $qty;
        $this->selected_prescription_data = $this->findPrescriptionDataById($rxId);
        $this->rx_order_type = app(UdddsService::class)->normalizeOrderType($this->selected_prescription_data['order_type'] ?? 'BASIC');

        $this->loadAvailableCharges($dmdcomb, $dmdctr);
        $this->showPrescribedItemModal = true;
    }

    public function searchGenericItem($rxId, $generic, $dmdcomb, $dmdctr, $empid)
    {
        $this->activatePrescriptionStockSearch($rxId, $generic, $dmdcomb, $dmdctr, $empid);
    }

    public function confirmDeactivateRx($rxId)
    {
        $this->rx_id = $rxId;
        $this->showDeactivateRxModal = true;
    }

    public function searchExtraGeneric($rxId, $generic, $dmdcomb, $dmdctr, $empid)
    {
        $this->activatePrescriptionStockSearch($rxId, $generic, $dmdcomb, $dmdctr, $empid);
    }

    public function openPrescribedItemFromAll($rxId, $dmdcomb, $dmdctr, $empid, $qty)
    {
        $this->uddds_start_date = $this->uddds_end_date = null;
        $this->uddds_choice = '1';
        $this->uddds_interval_days = 1;

        $this->rx_id = $rxId;
        $this->rx_dmdcomb = $dmdcomb;
        $this->rx_dmdctr = $dmdctr;
        $this->empid = $empid;
        $this->order_qty = $qty;
        $this->selected_prescription_data = $this->findPrescriptionDataById($rxId);
        $this->rx_order_type = app(UdddsService::class)->normalizeOrderType($this->selected_prescription_data['order_type'] ?? 'BASIC');

        $this->loadAvailableCharges($dmdcomb, $dmdctr);
        $this->showPrescribedItemModal = true;
    }

    public function searchGenericFromAll($rxId, $generic, $dmdcomb, $dmdctr, $empid)
    {
        $this->activatePrescriptionStockSearch($rxId, $generic, $dmdcomb, $dmdctr, $empid);
    }

    public function confirmDeactivatePrescription($rxId, $dmdcomb, $dmdctr, $empid)
    {
        $this->rx_id = $rxId;
        $this->rx_dmdcomb = $dmdcomb;
        $this->rx_dmdctr = $dmdctr;
        $this->empid = $empid;

        $this->showDeactivateRxModal = true;
    }

    public function selectIssueTag($selectedKey)
    {
        $tags = [
            'ems',
            'maip',
            'wholesale',
            'caf',
            'konsulta',
            'pcso',
            'phic',
            'is_ris',
            'pay'
        ];

        foreach ($tags as $tag) {
            $this->$tag = ($tag === $selectedKey);
        }
    }

    private array $processingSteps = [];
    private array $processingOutcome = ['status' => 'error', 'message' => 'No changes were confirmed. Refresh the orders before continuing.'];

    private function processingStep(int $index, ?string $detail = null): void
    {
        $this->stream(to: 'dispensing-progress-' . $this->getId(), content: view(
            'livewire.pharmacy.dispensing.processing-steps',
            ['steps' => $this->processingSteps, 'active' => $index, 'detail' => $detail]
        )->render(), replace: true);
    }

    private function processingProblem(string $message, bool $warning = false): void
    {
        $this->processingOutcome = ['status' => 'error', 'message' => $message];
        $warning ? $this->warning($message) : $this->error($message);
    }

    private function processDispensing(string $operation): array
    {
        if (!$this->requireDispensingClaim($this->selected_items)) return ['status' => 'error', 'message' => $this->dispensingClaimMessage];
        $this->processingSteps = $operation === 'charge'
            ? ['Validate selected orders', 'Wait for inventory access', 'Create charge slip and charge items', 'Update linked queue', 'Commit changes and prepare charge slip']
            : ['Refresh advisories and validate request', 'Wait for inventory access', 'Check orders and available stock', 'Issue medicines and record stock movements', 'Update queue and UDDDS schedule', 'Commit changes'];
        $this->processingOutcome = ['status' => 'error', 'message' => 'No changes were confirmed. Refresh the orders before continuing.'];
        try {
            $this->processingStep(0);
            if ($operation === 'issue') $this->clinicalCheck();
            $requiredStatus = $operation === 'charge' ? 'U' : 'P';
            if (!$this->selectionMatchesStatus($requiredStatus)) {
                $this->processingProblem($operation === 'charge' ? 'Select only pending items to charge.' : 'Select only charged items to issue.', true);
                return $this->processingOutcome;
            }
            $inventory = app(\App\Services\Pharmacy\InventoryMutation::class);
            $runner = $operation === 'issue' ? 'runForOrders' : 'runCharging';
            $arguments = $operation === 'issue' ? [$this->selected_items] : [$this->selected_items, $this->hpercode];
            $arguments[] = function () use ($operation) {
                $operation === 'charge' ? $this->perform_charge_items() : $this->perform_issue_order();
            };
            $arguments[] = function ($stage) {
                if ($stage === 'committing' && !in_array($this->processingOutcome['status'], ['success', 'warning'], true)) return;
                $this->processingStep(match ($stage) {
                    'waiting' => 1,
                    'acquired' => 2,
                    default => count($this->processingSteps) - 1,
                });
            };
            $inventory->$runner(...$arguments);
            // The transaction has returned: only now may the UI report success.
            if ($this->processingOutcome['status'] === 'success' || $this->processingOutcome['status'] === 'warning') {
                $this->processingStep(count($this->processingSteps));
                if ($operation === 'charge') {
                    $this->dispatch('open-charge-slip', pcchrgcod: $this->processingOutcome['pcchrgcod']);
                } elseif ($this->processingOutcome['status'] === 'warning') {
                    $this->warning($this->processingOutcome['message']);
                } else {
                    $this->success($this->processingOutcome['message']);
                }
            }
            return $this->processingOutcome;
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return ['status' => 'error', 'message' => implode(' ', \Illuminate\Support\Arr::flatten($exception->errors()))];
        } catch (\Throwable $exception) {
            report($exception);
            return ['status' => 'uncertain', 'message' => 'The result could not be confirmed. Refresh the orders before trying again.'];
        }
    }

    public function charge_items()
    {
        return $this->processDispensing('charge');
    }

    private function perform_charge_items()
    {
        if ($problem = app(UdddsService::class)->generatedOrderProblem($this->selected_items)) {
            $this->processingProblem($problem);
            return;
        }

        if (!$this->selectionMatchesStatus('U')) {
            $this->processingProblem('Select only pending items to charge.', true);
            return;
        }

        $charge_code = OrderChargeCode::create(['charge_desc' => 'a']);
        $cnt = 0;
        $pcchrgcod = 'P' . date('y') . '-' . sprintf('%07d', $charge_code->id);

        // The acquired stage already streams progress. Avoid rendering and flushing
        // HTML between writes while the transaction holds earlier order locks.
        $keys = array_unique(array_map(static fn ($key) => trim((string) $key, "'\""), $this->selected_items));
        $hospital = DB::connection('hospital');
        foreach ($keys as $docointkey) {
            $cnt += $hospital->update(
                "UPDATE hospital.dbo.hrxo SET pcchrgcod = ?, estatus = 'P' WHERE docointkey = " . \App\Support\HospitalKey::parameter($docointkey) . " AND hpercode = ? AND ((estatus = 'U' OR orderfrom = 'DRUMK' OR pchrgup = 0) AND pcchrgcod IS NULL)",
                [$pcchrgcod, $docointkey, $this->hpercode]
            );
        }

        if ($cnt && $cnt != 0) {
            $this->processingStep(3, $this->queueId ? null : 'No linked queue to update.');
            // Auto-link charge slip number and update queue status to ready
            DB::connection('hospital')->afterCommit(function () use ($pcchrgcod) {
                if ($this->queueId) {
                    $queue = PrescriptionQueue::find($this->queueId);
                    if ($queue && !$queue->isDispensed() && !$queue->isCancelled()) {
                        $queueService = app(PrescriptionQueueService::class);
                        $queueService->updateQueueStatus(
                            $this->queueId,
                            'ready',
                            auth()->user()->employeeid,
                            'Charge slip issued, ready for claiming: ' . $pcchrgcod
                        );

                        DB::connection('webapp')->table('prescription_queues')
                            ->where('id', $this->queueId)
                            ->update([
                                'charge_slip_no' => $pcchrgcod,
                                'charging_at' => now(),
                                'charged_by' => auth()->user()->employeeid,
                                'ready_at' => now(),
                            ]);
                        $this->queueChargeSlipNo = $pcchrgcod;
                        $this->currentQueueStatus = 'ready';
                    }
                }

            });

            $this->processingOutcome = ['status' => 'success', 'message' => 'Items charged successfully. Charge slip: ' . $pcchrgcod, 'pcchrgcod' => $pcchrgcod];
        } else {
            $this->processingProblem('No item to charge.');
        }
    }

    public function openIssueModal()
    {
        if (!$this->selectionMatchesStatus('P')) {
            $this->warning('Select only charged items to issue.');
            return;
        }

        if ($this->toecode === 'OPD') {
            $this->prescriptionClinicCode = app(OpdIssuanceClinics::class)
                ->forSelectedOrders($this->selected_items, $this->decryptEnccode());
            $this->deptcode = $this->prescriptionClinicCode;
        }

        $this->showIssueModal = true;
    }

    public function issue_order()
    {
        return $this->processDispensing('issue');
    }

    private function perform_issue_order()
    {
        $keys = array_map(function ($key) { return trim((string) $key, "'\""); }, $this->selected_items);
        $orders = DrugOrder::whereRaw(\App\Support\HospitalKey::orderPredicate($keys), array_values($keys))->orderBy('docointkey')->get();
        if ($orders->isEmpty() || $orders->count() !== count($keys) || $orders->contains(function ($order) { return (float) $order->qtyissued > 0 || $order->estatus === 'S'; })) {
            throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'Some selected orders are already issued or changed. Refresh the list.']);
        }
        if ($problem = app(UdddsService::class)->generatedOrderProblem($this->selected_items)) {
            $this->processingProblem($problem);
            return;
        }

        $enccode = $this->decryptEnccode();
        $cnt = 0;

        if (!$this->selectionMatchesStatus('P')) {
            $this->processingProblem('Select only charged items to issue.', true);
            return;
        }

        $rxos = $orders->filter(function ($order) {
            return $order->estatus === 'P' || $order->orderfrom === 'DRUMK' || (float) $order->pchrgup === 0.0;
        })->all();
        if (count($rxos) !== count($keys)) throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'Some selected orders are not ready to issue. Refresh the orders.']);

        $this->type = $this->resolveTransactionType();

        if ($this->toecode === 'OPD') {
            $clinics = app(OpdIssuanceClinics::class);
            $preferred = $clinics->forSelectedOrders($keys, $enccode);
            $this->validate(
                ['deptcode' => ['required', 'string', \Illuminate\Validation\Rule::in($clinics->options($preferred)->pluck('deptcode')->all())]],
                ['deptcode.required' => 'Select the prescribing OPD clinic.', 'deptcode.in' => 'Select a valid OPD clinic.'],
            );
        } elseif (!$this->isAdmittedEncounter() && $this->toecode != 'ER') {
            $this->validate(['deptcode' => 'required'], ['deptcode.required' => 'Please select department.']);
        }

        app(\App\Services\Pharmacy\InventoryMutation::class)->reserveStock($orders, $this->location_id);

        $tag = $this->type;

        foreach ($rxos as $index => $rxo) {
            $this->processingStep(3, 'Processing item ' . ($index + 1) . ' of ' . count($rxos));
            $stocks = $this->fetchStocksForIssue($rxo);

            if ($stocks) {
                $total_deduct = $rxo->pchrgqty;
                $docointkey = $rxo->docointkey;

                foreach ($stocks as $stock) {
                    $trans_qty = 0;
                    if ($total_deduct) {
                        if (!$rxo->ris) {
                            if ($total_deduct > $stock->stock_bal) {
                                $trans_qty = $stock->stock_bal;
                                $total_deduct -= $stock->stock_bal;
                                $stock_bal = 0;
                            } else {
                                $trans_qty = $total_deduct;
                                $stock_bal = $stock->stock_bal - $total_deduct;
                                $total_deduct = 0;
                            }
                            $cnt = app(\App\Services\Pharmacy\InventoryMutation::class)->deductStock($stock->id, $trans_qty);
                        } else {
                            $total_deduct = 0;
                            $cnt = 1;
                        }

                        $drug_concat = implode("", explode('_', $stock->drug_concat));

                        $this->logStockIssue(
                            $stock->id,
                            $docointkey,
                            $rxo->dmdcomb,
                            $rxo->dmdctr,
                            $rxo->loc_code,
                            $rxo->orderfrom,
                            $stock->exp_date,
                            $trans_qty,
                            $rxo->pchrgup,
                            $rxo->pcchrgamt,
                            auth()->id(),
                            $rxo->hpercode,
                            $rxo->enccode,
                            $this->toecode,
                            $rxo->pcchrgcod,
                            $tag,
                            $rxo->ris,
                            $stock->dmdprdte,
                            $stock->retail_price,
                            $drug_concat,
                            date('Y-m-d'),
                            now(),
                            null,
                            $stock->dmduprice
                        );
                    }
                }

                if ($total_deduct > 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Insufficient stock. Nothing was issued; refresh the orders.']);
                }
                if ($cnt == 1) {
                    $postedAt = now();
                    $cnt = DB::connection('hospital')->update(
                        "UPDATE hospital.dbo.hrxo SET estatus = 'S', qtyissued = ?, tx_type = ?, dodtepost = ?, dotmepost = ?, deptcode = ?
                         WHERE docointkey = " . \App\Support\HospitalKey::parameter($rxo->docointkey) . " AND (qtyissued IS NULL OR qtyissued = 0) AND estatus <> 'S' AND (estatus = 'P' OR orderfrom = 'DRUMK' OR pchrgup = 0)",
                        [$rxo->pchrgqty, $tag, $postedAt, $postedAt, (string) $this->deptcode, $rxo->docointkey],
                    );
                    if ($cnt !== 1) throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'The order changed. Nothing was issued; refresh the orders.']);
                    $this->logHrxoIssue(
                        $rxo->docointkey,
                        $rxo->enccode,
                        $rxo->hpercode,
                        $rxo->dmdcomb,
                        $rxo->dmdctr,
                        $rxo->pchrgqty,
                        auth()->user()->employeeid,
                        $rxo->orderfrom,
                        $rxo->pcchrgcod,
                        $rxo->pchrgup,
                        $rxo->ris,
                        $rxo->prescription_data_id,
                        now(),
                        $rxo->dmdprdte
                    );
                }
            } else {
                throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Insufficient stock. Nothing was issued; refresh the orders.']);
            }
        }

        if ($cnt == 1) {
            $this->showIssueModal = false;
            $this->resetIssueFlags();

            $this->processingStep(4);
            // Auto-update queue status when items are issued
            $this->autoUpdateQueueOnIssue();

            $activation = app(UdddsService::class)->activateOnIssued(array_map(fn ($order) => $order->docointkey, $rxos));
            if (!$activation['ok']) {
                $this->processingOutcome = ['status' => 'warning', 'message' => 'Order issued; UDDDS was not activated: ' . $activation['message']];
                return;
            }
            $this->processingOutcome = ['status' => 'success', 'message' => 'Order issued successfully.'];
        } else {
            $this->processingProblem('No item to issue.');
        }
    }

    public function add_item()
    {
        if (!$this->requireDispensingClaim()) return;
        return app(\App\Services\Pharmacy\InventoryMutation::class)->runForOrders([], function () {
            return $this->perform_add_item();
        });
    }

    private function perform_add_item()
    {
        $this->validate([
            'order_qty' => ['required', 'numeric', 'min:1'],
            'unit_price' => ['required', 'numeric'],
        ]);

        $dmdcomb = $this->item_dmdcomb;
        $dmdctr = $this->item_dmdctr;
        $chrgcode = $this->item_chrgcode;
        $loc_code = $this->item_loc_code;
        $dmdprdte = $this->item_dmdprdte;
        $id = $this->item_id;
        $available = $this->item_stock_bal ?? 0;
        $exp_date = $this->item_exp_date;

        $with_rx = ($dmdcomb == $this->rx_dmdcomb && $dmdctr == $this->rx_dmdctr)
            || $this->sameEquivalenceGroup($dmdcomb, $dmdctr, $this->rx_dmdcomb, $this->rx_dmdctr);
        $rx_id = $with_rx ? $this->rx_id : null;
        $empid = $with_rx ? $this->empid : null;
        $udddsFields = $this->udddsFields($rx_id);

        $this->type = $this->resolveTransactionType();

        if ($this->is_ris || $available >= $this->order_qty) {
            $originalEnccode = $this->decryptEnccode();
            $targetEnccode = $this->is_walkin_linked_encounter ? $this->resolveLatestWalkInEncounter() : $originalEnccode;
            $originalLinkEnccode = $targetEnccode !== $originalEnccode ? $originalEnccode : null;
            $docointkey = '0000040' . $this->hpercode . date('m/d/Yh:i:s', strtotime(now())) . $chrgcode . $dmdcomb . $dmdctr;

            $udddsColumns = $udddsFields ? ', ' . implode(', ', array_keys($udddsFields)) : '';
            $udddsValues = $udddsFields ? ', ' . implode(', ', array_map(fn ($value) => $value === false ? '0' : "'" . str_replace("'", "''", (string) $value) . "'", array_values($udddsFields))) : '';
            DB::connection('hospital')->insert("INSERT INTO hospital.dbo.hrxo(docointkey, enccode, hpercode, rxooccid, rxoref, dmdcomb, repdayno1, rxostatus,
                            rxolock, rxoupsw, rxoconfd, dmdctr, estatus, entryby, ordcon, orderupd, locacode, orderfrom, issuetype,
                            has_tag, tx_type, ris, pchrgqty, pchrgup, pcchrgamt, dodate, dotime, dodtepost, dotmepost, dmdprdte, exp_date, loc_code, item_id, remarks, prescription_data_id, prescribed_by, original_enccode{$udddsColumns} )
                        VALUES ( '" . $docointkey . "', '" . $targetEnccode . "', '" . $this->hpercode . "', '1', '1', '" . $dmdcomb . "', '1', 'A',
                            'N', 'N', 'N', '" . $dmdctr . "', 'U', '" . auth()->user()->employeeid . "', 'NEWOR', 'ACTIV', 'PHARM', '" . $chrgcode . "', 'c',
                            '" . ($this->type ? true : false) . "', '" . $this->type . "', '" . ($this->is_ris ? true : false) . "', '" . $this->order_qty . "', '" . $this->unit_price . "',
                            '" . $this->order_qty * $this->unit_price . "', '" . now() . "', '" . now() . "', '" . now() . "', '" . now() . "', '" . $dmdprdte . "', '" . $exp_date . "',
                            '" . $loc_code . "', '" . $id . "', '" . ($this->remarks ?? '') . "', '" . $rx_id . "', '" . $empid . "', " . ($originalLinkEnccode ? "'" . $originalLinkEnccode . "'" : "NULL") . "{$udddsValues} )");

            if ($with_rx) {
                DB::connection('webapp')->table('webapp.dbo.prescription_data')
                    ->where('id', $rx_id)
                    ->update(['stat' => 'I']);
            }

            $this->showAddItemModal = false;
            $this->resetDispensingFormExcept(
                'code',
                'enccode',
                'encdate',
                'hpercode',
                'toecode',
                'mssikey',
                'tacode',
                'patlast',
                'patfirst',
                'patmiddle',
                'diagtext',
                'wardname',
                'rmname',
                'billstat',
                'location_id',
                'hasEncounter',
                'can_add_items',
                'encounter',
                'charges',
                'generic',
                'rx_dmdcomb',
                'rx_dmdctr',
                'rx_id',
                'empid',
                'stocks',
                'selected_items',
                'patient',
                'charge_code_filter',
                'stocksDisplayCount',
                'active_prescription',
                'active_prescription_all',
                'extra_prescriptions',
                'extra_prescriptions_all',
                'adm',
                'summaries',
                'is_walkin_linked_encounter',
                'resolved_walkin_enccode',
            );
            $this->success('Item added.');
        } else {
            $this->error('Insufficient stock!');
        }
    }

    public function add_prescribed_item()
    {
        if (!$this->requireDispensingPrescription($this->rx_id)) return;
        $this->validate([
            'order_qty' => ['required', 'numeric', 'min:1'],
            'rx_charge_code' => ['required'],
        ]);

        $dmdcomb = $this->rx_dmdcomb;
        $dmdctr = $this->rx_dmdctr;
        $rx_id = $this->rx_id;
        $empid = $this->empid;
        $udddsFields = $this->udddsFields($rx_id);

        $this->type = $this->resolveTransactionType();

        $dm = $this->findVariantStock($dmdcomb, $dmdctr, $this->rx_charge_code);

        if ($dm) {
            $originalEnccode = $this->decryptEnccode();
            $targetEnccode = $this->is_walkin_linked_encounter ? $this->resolveLatestWalkInEncounter() : $originalEnccode;
            $originalLinkEnccode = $targetEnccode !== $originalEnccode ? $originalEnccode : null;

            DrugOrder::create(array_merge([
                'docointkey' => '0000040' . $this->hpercode . date('m/d/Yh:i:s', strtotime(now())) . $dm->chrgcode . $dm->dmdcomb . $dm->dmdctr,
                'enccode' => $targetEnccode,
                'hpercode' => $this->hpercode,
                'rxooccid' => '1',
                'rxoref' => '1',
                'dmdcomb' => $dm->dmdcomb,
                'repdayno1' => '1',
                'rxostatus' => 'A',
                'rxolock' => 'N',
                'rxoupsw' => 'N',
                'rxoconfd' => 'N',
                'dmdctr' => $dm->dmdctr,
                'estatus' => 'U',
                'entryby' => auth()->user()->employeeid,
                'ordcon' => 'NEWOR',
                'orderupd' => 'ACTIV',
                'locacode' => 'PHARM',
                'orderfrom' => $dm->chrgcode,
                'issuetype' => 'c',
                'has_tag' => $this->type ? true : false,
                'tx_type' => $this->type,
                'ris' => $this->is_ris ? true : false,
                'pchrgqty' => $this->order_qty,
                'pchrgup' => $dm->current_price->dmselprice,
                'pcchrgamt' => $this->order_qty * $dm->current_price->dmselprice,
                'dodate' => now(),
                'dotime' => now(),
                'dodtepost' => now(),
                'dotmepost' => now(),
                'dmdprdte' => $dm->dmdprdte,
                'exp_date' => $dm->exp_date,
                'loc_code' => $dm->loc_code,
                'item_id' => $dm->id,
                'remarks' => $this->remarks,
                'prescription_data_id' => $rx_id,
                'prescribed_by' => $empid,
                'original_enccode' => $originalLinkEnccode,
            ], $udddsFields));

            DB::connection('webapp')->table('webapp.dbo.prescription_data')
                ->where('id', $rx_id)
                ->update(['stat' => 'I']);

            $this->showPrescribedItemModal = false;
            $this->resetDispensingFormExcept(
                'code',
                'enccode',
                'encdate',
                'hpercode',
                'toecode',
                'mssikey',
                'tacode',
                'patlast',
                'patfirst',
                'patmiddle',
                'diagtext',
                'wardname',
                'rmname',
                'billstat',
                'location_id',
                'hasEncounter',
                'can_add_items',
                'encounter',
                'charges',
                'generic',
                'stocks',
                'selected_items',
                'patient',
                'charge_code_filter',
                'stocksDisplayCount',
                'active_prescription',
                'active_prescription_all',
                'extra_prescriptions',
                'extra_prescriptions_all',
                'adm',
                'summaries',
                'is_walkin_linked_encounter',
                'resolved_walkin_enccode',
            );
            $this->success('Item added.');
        } else {
            $this->error('Insufficient stock!');
        }
    }

    public function delete_item()
    {
        if (!$this->requireDispensingClaim($this->selected_items)) return;
        if (!$this->selectionMatchesStatus('U')) {
            $this->warning('Select only pending items to delete.');
            return;
        }

        $placeholders = implode(',', array_fill(0, count($this->selected_items), '?'));

        DB::connection('hospital')->delete(
            "DELETE FROM hrxo
                    WHERE docointkey IN ($placeholders)
                    AND estatus = 'U' AND (pcchrgcod IS NULL OR pcchrgcod = '')",
            $this->selected_items
        );

        $this->reset('selected_items');
        $this->success('Selected item/s deleted!');
    }

    public function return_issued(DrugOrder $item)
    {
        if (!$this->requireDispensingClaim([$item->docointkey])) {
            return ['status' => 'error', 'message' => $this->dispensingClaimMessage];
        }
        $this->processingSteps = ['Validate return request', 'Wait for inventory access', 'Check issued batches and patient charge', 'Return stock and update patient charge', 'Verify totals and commit changes'];
        try {
            $this->processingStep(0);
            $persistence = app(\App\Services\Pharmacy\ReturnPersistence::class);
            $receipt = app(\App\Services\Pharmacy\InventoryMutation::class)->runForOrders([$item->docointkey], function () use ($item) {
                return $this->perform_return_issued($item);
            }, function ($stage) {
                $this->processingStep(match ($stage) {
                    'waiting' => 1,
                    'acquired' => 2,
                    default => 4,
                });
            }, [$persistence, 'verify']);
            if ($receipt === null) return ['status' => 'error', 'message' => 'Item already returned.'];
            $this->processingStep(count($this->processingSteps));
            $this->showReturnModal = false;
            $this->success('Item returned.');
            return ['status' => 'success', 'message' => 'Item returned.'];
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return ['status' => 'error', 'message' => implode(' ', \Illuminate\Support\Arr::flatten($exception->errors()))];
        } catch (\Throwable $exception) {
            report($exception);
            return ['status' => 'uncertain', 'message' => 'The return result could not be confirmed. Refresh the orders before trying again.'];
        }
    }

    private function perform_return_issued(DrugOrder $item)
    {
        $item = DrugOrder::on('hospital')->whereRaw('docointkey = ' . \App\Support\HospitalKey::parameter($item->docointkey), [$item->docointkey])->lockForUpdate()->firstOrFail();
        $this->validate([
            'return_qty' => ['required', 'numeric', 'min:1', 'max:' . $item->qtyissued],
            'unit_price' => 'required',
            'docointkey' => 'required',
        ]);

        $isReturned = DrugOrderReturn::on('hospital')->where('docointkey', $item->docointkey)->count();

        if ($isReturned) {
            $this->error('Item already returned.');
            return;
        }

        $employeeid = auth()->user()->employeeid;

        $returnFields = array_merge([
            'docointkey' => $item->docointkey,
            'enccode' => $item->enccode,
            'hpercode' => $item->hpercode,
            'dmdcomb' => $item->dmdcomb,
            'returndate' => now(),
            'returntime' => now(),
            'qty' => $this->return_qty,
            'returnby' => $employeeid,
            'status' => 'A',
            'rxolock' => 'N',
            'updsw' => 'N',
            'confdl' => 'N',
            'entryby' => $employeeid,
            'locacode' => $item->locacode,
            'dmdctr' => $item->dmdctr,
            'dmdprdte' => $item->dmdprdte,
            'remarks' => $item->remarks,
            'returnfrom' => $item->orderfrom,
            'chrgcode' => $item->orderfrom,
            'pcchrgcod' => $item->pcchrgcod,
            'rcode' => '',
            'unitprice' => $item->pchrgup,
            'pchrgup' => $item->pchrgup,
            'loc_code' => $this->location_id,
        ], \App\Services\Pharmacy\UdddsTransactionMetadata::forReturn($item));
        $issued_items = DrugStockIssue::on('hospital')->whereRaw('docointkey = ' . \App\Support\HospitalKey::parameter($item->docointkey), [$item->docointkey])->with('stock')->latest()->get();
        $returns = app(\App\Services\Pharmacy\InventoryMutation::class)->planReturns($issued_items, $this->return_qty, $item, $this->location_id);
        $persistence = app(\App\Services\Pharmacy\ReturnPersistence::class);
        $this->processingStep(3);
        $receipt = $persistence->record($item, $returnFields);

        foreach ($returns as $return) {
            $stock_issued = $return['issue'];
            $returned_qty = $return['quantity'];
            $stock_issued->qty -= $returned_qty;
            $stock_issued->returned_qty = (float) $stock_issued->returned_qty + $returned_qty;
            $stock = $return['stock'];
            $stock->stock_bal = $stock->stock_bal + $returned_qty;

            $date = Carbon::parse(now())->format('Y-m-d');

            $logIdentity = [
                'loc_code' => $this->location_id,
                'dmdcomb' => $stock_issued->stock->dmdcomb,
                'dmdctr' => $stock_issued->stock->dmdctr,
                'chrgcode' => $stock_issued->stock->chrgcode,
                'unit_cost' => $stock_issued->stock->current_price ? $stock_issued->stock->current_price->acquisition_cost : 0,
                'unit_price' => $stock_issued->stock->retail_price,
                'consumption_id' => null,
            ];
            app(\App\Services\Pharmacy\InventoryMutation::class)->incrementRecord(DrugStockLog::class, $logIdentity, [
                'return_qty' => ($returned_qty),
            ]);
            $drug_concat = implode('', explode('_', $stock_issued->stock->drug_concat));
            $cardIdentity = [
                'chrgcode' => $logIdentity['chrgcode'], 'loc_code' => $logIdentity['loc_code'],
                'dmdcomb' => $logIdentity['dmdcomb'], 'dmdctr' => $logIdentity['dmdctr'],
                'exp_date' => $stock_issued->stock->exp_date, 'stock_date' => $date,
                'drug_concat' => $drug_concat, 'dmdprdte' => $stock_issued->stock->dmdprdte,
                'io_trans_ref_no' => $item->pcchrgcod,
            ];
            app(\App\Services\Pharmacy\InventoryMutation::class)->incrementRecord(DrugStockCard::class, $cardIdentity, [
                'rec' => $returned_qty, 'bal' => $returned_qty,
            ]);
            $persistence->saveInventory($stock);
            $persistence->saveInventory($stock_issued);
        }

        return $receipt;
    }

    public function update_remarks()
    {
        if (!$this->requireDispensingClaim([$this->selected_remarks])) return;
        $this->validate(['selected_remarks' => ['required'], 'new_remarks' => ['nullable', 'string', 'max:255']]);
        $rxo = DrugOrder::whereRaw('docointkey = ' . \App\Support\HospitalKey::parameter($this->selected_remarks), [$this->selected_remarks])->first();
        $rxo->remarks = $this->new_remarks;
        $rxo->save();
        $this->closeRemarksModal();
        $this->success('Remarks updated');
    }

    public function update_qty()
    {
        if (!$this->requireDispensingClaim([$this->docointkey])) return;
        return app(\App\Services\Pharmacy\InventoryMutation::class)->runForOrders([$this->docointkey], function () {
            return $this->perform_update_qty();
        });
    }

    private function perform_update_qty()
    {
        $this->validate([
            'order_qty' => ['required', 'numeric', 'min:1'],
        ]);
        DrugOrder::where('docointkey', $this->docointkey)
            ->update([
                'pchrgqty' => $this->order_qty,
                'pchrgup' => $this->unit_price,
                'pcchrgamt' => $this->order_qty * $this->unit_price
            ]);
        $this->showUpdateQtyModal = false;
        $this->success('Order updated!');
    }

    public function deactivate_rx()
    {
        if (!$this->requireDispensingPrescription($this->rx_id)) return;
        $data = PrescriptionData::find($this->rx_id);
        $data->stat = 'I';
        $data->addtl_remarks = $this->adttl_remarks;
        $data->save();
        $this->showDeactivateRxModal = false;
        $this->success('Prescription deactivated!');
    }

    public function reactivate_rx($rxId)
    {
        if (!$this->requireDispensingPrescription($rxId)) return;
        $data = PrescriptionData::find($rxId);
        if ($data) {
            if (!app(PrescriptionReactivationService::class)->hasActiveEncounter((int) $data->id)) {
                $this->warning('Only prescription items from active admitted encounters can be reordered.');
                return;
            }

            $reorderedAt = now('Asia/Manila');
            $data->stat = 'A';
            $data->active_date = $reorderedAt;
            $data->save();
            app(PrescriptionReactivationService::class)->logReorder(
                (int) $data->id,
                'manual',
                $reorderedAt,
                'Manual reorder from dispensing encounter',
                auth()->user()?->name ?? (string) auth()->id()
            );
            $this->success('Prescription reordered manually!');
        }
    }

    #[On('updateSelectedItems')]
    public function updateSelectedItems($items)
    {
        $this->selected_items = $items;
    }

    private function selectionMatchesStatus(string $status): bool
    {
        $keys = array_unique($this->selected_items);
        if (empty($keys)) {
            return false;
        }

        $orders = collect($this->fetchOrders($this->decryptEnccode()))->keyBy('docointkey');

        return collect($keys)->every(function ($key) use ($orders, $status) {
            $order = $orders->get($key);
            return $order && $order->estatus === $status
                && ($status === 'U' ? empty($order->pcchrgcod) : !empty($order->pcchrgcod));
        });
    }

    public function loadMoreStocks()
    {
        $this->stocksDisplayCount += 50;
    }

    public function updatedChargeCodeFilter()
    {
        $this->stocksDisplayCount = 50;
    }

    public function updatedGeneric()
    {
        $this->stocksDisplayCount = 50;
        if ($this->stockSearchMode === 'equivalence') {
            $this->clearStockPrescriptionFilter(false);
        }
    }

    public function clearStockPrescriptionFilter(bool $clearSearch = true): void
    {
        $this->stockSearchMode = 'text';
        $this->stockSearchPrescriptionLabel = '';
        $this->stockSearchGroupMemberCount = 0;
        $this->rx_id = null;
        $this->rx_dmdcomb = null;
        $this->rx_dmdctr = null;
        $this->empid = null;
        $this->matched_prescription_data = [];
        $this->selected_prescription_data = null;
        if ($clearSearch) {
            $this->generic = '';
        }
        $this->stocksDisplayCount = 50;
    }

    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    // Encounter / Prescription Selector
    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function openEncounterSelector()
    {
        $this->reset('encounter_area_filter');
        $this->reset('selector_search_hpercode', 'selector_search_lastname', 'selector_search_firstname', 'selector_patient_results');

        if ($this->hpercode) {
            $this->selector_selected_hpercode = $this->hpercode;
            $this->selector_patient_name = trim($this->patlast . ', ' . $this->patfirst . ' ' . $this->patmiddle);
            $this->loadPatientEncountersList();
        } else {
            $this->selector_selected_hpercode = null;
            $this->selector_patient_name = null;
            $this->patient_encounters = [];
        }

        $this->showEncounterSelectorModal = true;
    }

    public function openChangePatient()
    {
        $this->reset('selector_search_hpercode', 'selector_search_lastname', 'selector_search_firstname', 'selector_patient_results');
        $this->selector_selected_hpercode = null;
        $this->selector_patient_name = null;
        $this->patient_encounters = [];
        $this->reset('selected_encounter_code', 'selected_encounter_prescriptions');

        $this->showEncounterSelectorModal = true;
    }

    public function selectorSearchPatients()
    {
        $query = Patient::query();

        if ($this->selector_search_hpercode) {
            $query->where('hpercode', 'LIKE', $this->selector_search_hpercode . '%');
        }
        if ($this->selector_search_lastname) {
            $query->where('patlast', 'LIKE', $this->selector_search_lastname . '%');
        }
        if ($this->selector_search_firstname) {
            $query->where('patfirst', 'LIKE', $this->selector_search_firstname . '%');
        }

        if (!$this->selector_search_hpercode && !$this->selector_search_lastname && !$this->selector_search_firstname) {
            $this->warning('Please enter at least one search criteria.');
            return;
        }

        $this->selector_patient_results = $query->orderBy('patlast')->orderBy('patfirst')->limit(50)->get();

        if ($this->selector_patient_results->isEmpty()) {
            $this->warning('No patients found.');
        } elseif ($this->selector_search_hpercode && $this->selector_patient_results->count() === 1) {
            $this->selectorSelectPatient($this->selector_patient_results->first()->hpercode);
        }
    }

    public function selectorSelectPatient($hpercode)
    {
        $patient = Patient::where('hpercode', $hpercode)->first();
        if (!$patient) return;

        $this->selector_selected_hpercode = $hpercode;
        $this->selector_patient_name = trim($patient->patlast . ', ' . $patient->patfirst . ' ' . $patient->patmiddle);
        $this->selector_patient_results = [];
        $this->reset('encounter_area_filter');

        $this->loadPatientEncountersList();
    }

    public function selectorClearPatient()
    {
        $this->selector_selected_hpercode = null;
        $this->selector_patient_name = null;
        $this->patient_encounters = [];
        $this->reset('selected_encounter_code', 'selected_encounter_prescriptions', 'selected_encounter_orders', 'encounter_detail_tab');
    }

    public function loadPatientEncountersList()
    {
        $hpercode = $this->selector_selected_hpercode;
        if (!$hpercode) return;

        $filter = $this->encounter_area_filter;

        $toecodeFilter = match ($filter) {
            'ward' => "AND enctr.toecode IN ('ADM', 'OPDAD', 'ERADM')",
            'er' => "AND enctr.toecode = 'ER'",
            'opd' => "AND enctr.toecode = 'OPD'",
            default => "AND enctr.toecode != 'WALKN'",
        };

        $this->patient_encounters = collect(DB::connection('hospital')->select("
            SELECT TOP 20
                enctr.enccode,
                enctr.toecode,
                enctr.encdate,
                ward.wardname,
                room.rmname,
                diag.diagtext,
                track.billstat,
                (SELECT COUNT(*) FROM webapp.dbo.prescription rx WITH (NOLOCK)
                    INNER JOIN webapp.dbo.prescription_data rd WITH (NOLOCK) ON rx.id = rd.presc_id
                    WHERE rx.enccode = enctr.enccode AND rd.stat = 'A') AS active_rx_count,
                (SELECT COUNT(*) FROM hospital.dbo.hrxo WITH (NOLOCK)
                    WHERE hrxo.enccode = enctr.enccode) AS order_count
            FROM hospital.dbo.henctr enctr WITH (NOLOCK)
                LEFT JOIN hospital.dbo.hactrack track WITH (NOLOCK) ON enctr.enccode = track.enccode
                LEFT JOIN hospital.dbo.hencdiag diag WITH (NOLOCK) ON enctr.enccode = diag.enccode
                LEFT JOIN hospital.dbo.hpatroom patroom WITH (NOLOCK) ON enctr.enccode = patroom.enccode
                LEFT JOIN hospital.dbo.hward ward WITH (NOLOCK) ON patroom.wardcode = ward.wardcode
                LEFT JOIN hospital.dbo.hroom room WITH (NOLOCK) ON patroom.rmintkey = room.rmintkey
            WHERE enctr.hpercode = ?
                {$toecodeFilter}
            ORDER BY enctr.encdate DESC
        ", [$hpercode]))->all();

        $this->reset('selected_encounter_code', 'selected_encounter_prescriptions', 'selected_encounter_orders', 'encounter_detail_tab');

        if ($filter === 'all' && count($this->patient_encounters) === 1) {
            $this->selectEncounterPrescriptions($this->patient_encounters[0]->enccode);
        }
    }

    public function updatedEncounterAreaFilter()
    {
        $this->loadPatientEncountersList();
    }

    public function selectEncounterPrescriptions($enccode)
    {
        $drugDescription = DrugDescription::fromMaster('hdmhdr');
        $this->selected_encounter_code = $enccode;

        $this->selected_encounter_prescriptions = Prescription::where('enccode', $enccode)
            ->with('data_active')
            ->has('data_active')
            ->get();

        $this->selected_encounter_orders = DB::connection('hospital')->select("
            SELECT hrxo.docointkey, hrxo.pcchrgcod, hrxo.dodate, hrxo.pchrgqty, hrxo.estatus,
                   hrxo.qtyissued, hrxo.pchrgup, hrxo.pcchrgamt, {$drugDescription} AS drug_concat,
                   hcharge.chrgdesc, hrxo.remarks, hrxo.tx_type, hrxo.prescription_data_id,
                   hrxo.dmdcomb, hrxo.dmdctr, hrxo.original_enccode
            FROM hospital.dbo.hrxo WITH (NOLOCK)
            INNER JOIN hospital.dbo.hdmhdr ON hdmhdr.dmdcomb = hrxo.dmdcomb AND hdmhdr.dmdctr = hrxo.dmdctr
            INNER JOIN hospital.dbo.hcharge ON hrxo.orderfrom = hcharge.chrgcode
            WHERE hrxo.enccode = ?
            ORDER BY hrxo.dodate DESC
        ", [$enccode]);
    }

    public function initiateWalkIn()
    {
        if (!$this->selector_selected_hpercode) {
            $this->error('Please select a patient first.');
            return;
        }

        // Check for existing walk-in encounter
        $existingWalkIn = EncounterLog::where('encstat', 'W')
            ->where('toecode', 'WALKN')
            ->where('hpercode', $this->selector_selected_hpercode)
            ->latest('encdate')
            ->first();

        if ($existingWalkIn) {
            $this->navigateToEncounter($existingWalkIn->enccode);
            return;
        }

        // Create new walk-in encounter
        $newEnccode = '0000040' . $this->selector_selected_hpercode . date('mdYHis');

        $newEncounter = EncounterLog::create([
            'enccode' => $newEnccode,
            'fhud' => '0000040',
            'hpercode' => $this->selector_selected_hpercode,
            'encdate' => now(),
            'enctime' => now(),
            'toecode' => 'WALKN',
            'sopcode1' => 'SELPA',
            'encstat' => 'W',
            'confdl' => 'N',
        ]);

        $this->success('Walk-in encounter created successfully.');
        $this->navigateToEncounter($newEncounter->enccode);
    }

    public function navigateToEncounter($enccode)
    {
        if ($this->hpercode) $this->finishDispensing();
        $encrypted = Crypt::encrypt(str_replace(' ', '--', $enccode));
        return $this->redirect(route('dispensing.view.enctr', ['enccode' => $encrypted]), navigate: false);
    }

    public function addPrescriptionFromEncounter($rxId, $dmdcomb, $dmdctr, $empid, $qty)
    {
        if (!$this->hasEncounter) {
            $this->warning('Please navigate to an encounter first before adding prescriptions.');
            return;
        }

        $this->rx_id = $rxId;
        $this->rx_dmdcomb = $dmdcomb;
        $this->rx_dmdctr = $dmdctr;
        $this->empid = $empid;
        $this->order_qty = $qty;

        if ($this->toecode == 'OPD' || $this->toecode == 'WALKN') {
            $this->loadAvailableCharges($dmdcomb, $dmdctr);
            $this->showEncounterSelectorModal = false;
            $this->showPrescribedItemModal = true;
        } else {
            $drugLabel = Drug::select('drug_concat')
                ->where('dmdcomb', $dmdcomb)
                ->where('dmdctr', $dmdctr)
                ->first()?->drug_concat ?? '';

            $this->activatePrescriptionStockSearch($rxId, $drugLabel, $dmdcomb, $dmdctr, $empid);

            $this->showEncounterSelectorModal = false;
        }
    }

    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    // Rx/Orders Browsing (Area-Based)
    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function switchSelectorMode($mode)
    {
        $this->selector_mode = $mode;
        if ($mode === 'rx_orders') {
            $this->loadRxBrowseResults();
        }
    }

    public function setRxBrowseArea($area)
    {
        $this->rx_browse_area = $area;
        $this->rx_browse_search = '';
        $this->rx_browse_tag_filter = 'all';
        $this->rx_browse_wardcode = '';
        $this->loadRxBrowseResults();
    }

    public function setRxBrowseTagFilter($filter)
    {
        $this->rx_browse_tag_filter = $filter;
    }

    public function updatedRxBrowseDate()
    {
        $this->loadRxBrowseResults();
    }

    public function updatedRxBrowseWardcode()
    {
        $this->loadRxBrowseResults();
    }

    public function loadRxBrowseResults()
    {
        $area = $this->rx_browse_area;

        if ($area === 'opd') {
            $this->loadRxBrowseOpd();
        } elseif ($area === 'ward') {
            $this->loadRxBrowseWard();
        } elseif ($area === 'er') {
            $this->loadRxBrowseEr();
        }
    }

    private function loadRxBrowseOpd(): void
    {
        $from = Carbon::parse($this->rx_browse_date)->startOfDay();
        $to = Carbon::parse($this->rx_browse_date)->endOfDay();

        $this->rx_browse_results = DB::connection('hospital')->select("
            SELECT
                enctr.enccode, opd.opddate, opd.opdtime, enctr.hpercode,
                pt.patfirst, pt.patmiddle, pt.patlast, pt.patsuffix,
                mss.mssikey, ser.tsdesc,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A'
                    AND (data.order_type = '' OR data.order_type IS NULL)) AS basic,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A' AND data.order_type = 'G24') AS g24,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A' AND data.order_type = 'OR') AS 'or'
            FROM hospital.dbo.henctr enctr WITH (NOLOCK)
                RIGHT JOIN webapp.dbo.prescription rx WITH (NOLOCK) ON enctr.enccode = rx.enccode
                LEFT JOIN hospital.dbo.hopdlog opd WITH (NOLOCK) ON enctr.enccode = opd.enccode
                RIGHT JOIN hospital.dbo.hperson pt WITH (NOLOCK) ON enctr.hpercode = pt.hpercode
                LEFT JOIN hospital.dbo.hpatmss mss WITH (NOLOCK) ON enctr.enccode = mss.enccode
                LEFT JOIN hospital.dbo.htypser ser WITH (NOLOCK) ON opd.tscode = ser.tscode
            WHERE opdtime BETWEEN ? AND ?
                AND toecode = 'OPD' AND rx.stat = 'A'
            ORDER BY pt.patlast ASC, pt.patfirst ASC, pt.patmiddle ASC, rx.created_at DESC
        ", [$from, $to]);
    }

    private function loadRxBrowseWard(): void
    {
        $wardFilter = $this->rx_browse_wardcode ? "AND ward.wardcode = ?" : "";
        $params = $this->rx_browse_wardcode ? [$this->rx_browse_wardcode] : [];

        $this->rx_browse_results = DB::connection('hospital')->select("
            SELECT
                enctr.enccode, adm.admdate, enctr.hpercode,
                pt.patfirst, pt.patmiddle, pt.patlast, pt.patsuffix,
                room.rmname, ward.wardname, ward.wardcode, mss.mssikey,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A'
                    AND (data.order_type = '' OR data.order_type IS NULL)) AS basic,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A' AND data.order_type = 'G24') AS g24,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A' AND data.order_type = 'OR') AS 'or'
            FROM hospital.dbo.henctr enctr WITH (NOLOCK)
                RIGHT JOIN webapp.dbo.prescription rx WITH (NOLOCK) ON enctr.enccode = rx.enccode
                LEFT JOIN hospital.dbo.hadmlog adm WITH (NOLOCK) ON enctr.enccode = adm.enccode
                RIGHT JOIN hospital.dbo.hpatroom pat_room WITH (NOLOCK) ON rx.enccode = pat_room.enccode
                RIGHT JOIN hospital.dbo.hroom room WITH (NOLOCK) ON pat_room.rmintkey = room.rmintkey
                RIGHT JOIN hospital.dbo.hward ward WITH (NOLOCK) ON pat_room.wardcode = ward.wardcode
                RIGHT JOIN hospital.dbo.hperson pt WITH (NOLOCK) ON enctr.hpercode = pt.hpercode
                LEFT JOIN hospital.dbo.hpatmss mss WITH (NOLOCK) ON enctr.enccode = mss.enccode
            WHERE (toecode = 'ADM' OR toecode = 'OPDAD' OR toecode = 'ERADM')
                AND pat_room.patrmstat = 'A' AND rx.stat = 'A'
                {$wardFilter}
            ORDER BY pt.patlast ASC, pt.patfirst ASC, pt.patmiddle ASC, rx.created_at DESC
        ", $params);
    }

    private function loadRxBrowseEr(): void
    {
        $from = Carbon::parse($this->rx_browse_date)->subDay()->startOfDay();
        $to = Carbon::parse($this->rx_browse_date)->endOfDay();

        $this->rx_browse_results = DB::connection('hospital')->select("
            SELECT
                enctr.enccode, er.erdate, er.ertime, enctr.hpercode,
                pt.patfirst, pt.patmiddle, pt.patlast, pt.patsuffix,
                ser.tsdesc, mss.mssikey,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A'
                    AND (data.order_type = '' OR data.order_type IS NULL)) AS basic,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A' AND data.order_type = 'G24') AS g24,
                (SELECT COUNT(qty) FROM webapp.dbo.prescription_data data WITH (NOLOCK)
                    WHERE rx.id = data.presc_id AND data.stat = 'A' AND data.order_type = 'OR') AS 'or'
            FROM hospital.dbo.henctr enctr WITH (NOLOCK)
                LEFT JOIN webapp.dbo.prescription rx WITH (NOLOCK) ON enctr.enccode = rx.enccode
                LEFT JOIN hospital.dbo.herlog er WITH (NOLOCK) ON enctr.enccode = er.enccode
                LEFT JOIN hospital.dbo.hperson pt WITH (NOLOCK) ON enctr.hpercode = pt.hpercode
                LEFT JOIN hospital.dbo.htypser ser WITH (NOLOCK) ON er.tscode = ser.tscode
                LEFT JOIN hospital.dbo.hpatmss mss WITH (NOLOCK) ON enctr.enccode = mss.enccode
            WHERE erdate BETWEEN ? AND ?
                AND toecode = 'ER' AND erstat = 'A'
            ORDER BY pt.patlast ASC, pt.patfirst ASC, pt.patmiddle ASC
        ", [$from, $to]);
    }

    public function rxBrowseSelectEncounter($enccode)
    {
        $encrypted = Crypt::encrypt(str_replace(' ', '--', $enccode));
        return $this->redirect(route('dispensing.view.enctr', ['enccode' => $encrypted]), navigate: false);
    }

    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    // Helper Methods (Extracted & Reusable)
    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    private function loadAvailableCharges(string $dmdcomb, string $dmdctr): void
    {
        $stockDescription = DrugDescription::fromStock('pharm_drug_stocks');
        $this->rx_charge_code = null;
        $drugName = $this->resolveDrugNameFromCodes($dmdcomb, $dmdctr);

        $this->rx_available_charges = DB::connection('hospital')->select("
            SELECT
                pharm_drug_stocks.chrgcode,
                hcharge.chrgdesc,
                SUM(pharm_drug_stocks.stock_bal) AS stock_bal
            FROM hospital.dbo.pharm_drug_stocks WITH (NOLOCK)
            INNER JOIN hospital.dbo.hcharge ON hcharge.chrgcode = pharm_drug_stocks.chrgcode
            WHERE (
                    (pharm_drug_stocks.dmdcomb = ? AND pharm_drug_stocks.dmdctr = ?)
                    OR REPLACE(LTRIM(RTRIM({$stockDescription})), '_,', ' ') = ?
                )
                AND pharm_drug_stocks.loc_code = ?
                AND pharm_drug_stocks.stock_bal > 0
            GROUP BY pharm_drug_stocks.chrgcode, hcharge.chrgdesc
            ORDER BY hcharge.chrgdesc
        ", [$dmdcomb, $dmdctr, $drugName, $this->location_id]);
    }

    private function decryptEnccode(): string
    {
        return str_replace('--', ' ', Crypt::decrypt($this->enccode));
    }

    private function isAdmittedEncounter(): bool
    {
        return in_array($this->toecode, ['ADM', 'OPDAD', 'ERADM']);
    }

    private function shouldUseWalkInLinkedProcess(string $enccode, string $toecode, ?string $billstat): bool
    {
        if (!in_array($toecode, ['ADM', 'OPDAD', 'ERADM', 'ER'])) {
            return false;
        }

        return $billstat == '02' || $billstat == '03';
    }

    public function isMghTransaction(): bool
    {
        return $this->is_walkin_linked_encounter;
    }

    private function getLatestWalkInEncounter(): ?string
    {
        $walkIn = EncounterLog::where('encstat', 'W')
            ->where('toecode', 'WALKN')
            ->where('hpercode', $this->hpercode)
            ->latest('encdate')
            ->first();

        return $walkIn?->enccode;
    }

    private function resolveLatestWalkInEncounter(): string
    {
        if ($this->resolved_walkin_enccode) {
            return $this->resolved_walkin_enccode;
        }

        $existingWalkIn = $this->getLatestWalkInEncounter();
        if ($existingWalkIn) {
            $this->resolved_walkin_enccode = $existingWalkIn;
            return $existingWalkIn;
        }

        $newEnccode = '0000040' . $this->hpercode . date('m/d/Yh:i:s', strtotime(now()));

        EncounterLog::create([
            'enccode' => $newEnccode,
            'fhud' => '0000040',
            'hpercode' => $this->hpercode,
            'encdate' => now(),
            'enctime' => now(),
            'toecode' => 'WALKN',
            'sopcode1' => 'SELPA',
            'encstat' => 'W',
            'confdl' => 'N',
        ]);

        $this->resolved_walkin_enccode = $newEnccode;

        return $newEnccode;
    }

    protected function mappedAccommodationType(): ?string
    {
        // Legacy encounter logs retain accommodation when henctr is reclassified for PHIC.
        switch (strtoupper(trim((string) $this->tacode))) {
            case 'ADPAY':
            case 'PAY':
            case 'MEDPY':
            case 'SECIT':
            case 'PHPAD':
            case 'NPHPA':
                return 'pay';
            case 'SERVI':
            case 'MEDCH':
            case 'PHSED':
            case 'PHICI':
            case 'NPHSE':
                return 'service';
            case 'EMS':
            case 'EMSME':
            case 'EMSDE':
                return 'ems';
            default:
                return null;
        }
    }

    public function getAccommodationLabel(): string
    {
        $type = $this->mappedAccommodationType();

        return $type === 'ems' ? 'EMS' : ($type ? ucfirst($type) : 'Unclassified');
    }

    protected function accommodationTransactionType(): string
    {
        $type = $this->mappedAccommodationType();
        if ($type !== null) {
            return $type;
        }

        throw \Illuminate\Validation\ValidationException::withMessages([
            'transaction' => 'The encounter accommodation is missing or unrecognized. Correct it in registration before dispensing.',
        ]);
    }

    private function resolveTransactionType(): string
    {
        if ($this->isMghTransaction()) {
            return 'mgh';
        }

        if ($this->isAdmittedEncounter()) {
            return $this->accommodationTransactionType();
        }

        return match (true) {
            $this->ems => 'ems',
            $this->maip => 'maip',
            $this->wholesale => 'wholesale',
            (bool) $this->service => 'service',
            $this->caf => 'caf',
            $this->is_ris => 'ris',
            $this->pcso => 'pcso',
            $this->phic => 'phic',
            $this->konsulta => 'konsulta',
            $this->doh_free => 'doh_free',
            default => 'opdpay',
        };
    }

    public function getMssClassification(): string
    {
        return match ($this->mssikey) {
            'MSSA11111999', 'MSSB11111999' => 'Fully Pay',
            'MSSC111111999' => 'Partial Pay',
            'MSSC211111999' => 'Partial Pay',
            'MSSC311111999' => 'Partial Pay',
            'MSSD11111999' => 'Indigent',
            default => '---',
        };
    }

    private function resetIssueFlags(): void
    {
        $this->ems = false;
        $this->maip = false;
        $this->wholesale = false;
        $this->caf = false;
        $this->konsulta = false;
        $this->pcso = false;
        $this->phic = false;
        $this->pay = false;
        $this->service = false;
        $this->doh_free = false;
        $this->is_ris = false;
        $this->bnb = false;
        $this->deptcode = null;
        $this->prescriptionClinicCode = null;
    }

    private function loadPrescriptions(string $enccode, $encounter): void
    {
        $this->active_prescription = Prescription::where('enccode', $enccode)->with('data_active')->has('data_active')->get();
        $this->active_prescription_all = Prescription::where('enccode', $enccode)->with('data')->get();

        $past_log = match ($encounter->toecode) {
            'ADM' => EncounterLog::where('hpercode', $encounter->hpercode)
                ->whereIn('toecode', ['ERADM', 'OPDAD'])
                ->latest('encdate')->first(),
            'OPDAD' => EncounterLog::where('hpercode', $encounter->hpercode)
                ->where('toecode', 'OPD')
                ->latest('encdate')->first(),
            'ERADM' => EncounterLog::where('hpercode', $encounter->hpercode)
                ->where('toecode', 'ER')
                ->latest('encdate')->first(),
            default => null,
        };

        if ($past_log) {
            $this->extra_prescriptions = Prescription::where('enccode', $past_log->enccode)->with('data_active')->has('data_active')->get();
            $this->extra_prescriptions_all = Prescription::where('enccode', $past_log->enccode)->with('data')->get();
        }
    }

    private function findMatchingPrescriptionData(string $dmdcomb, string $dmdctr, string $drugConcat): array
    {
        $matches = [];
        $selectedDrugName = $this->normalizeDrugName($drugConcat);

        foreach ($this->active_prescription as $prescription) {
            foreach (($prescription->data_active ?? []) as $data) {
                $prescriptionDrugName = $this->normalizeDrugName($data->dm?->drug_concat());

                if (
                    ($data->dmdcomb !== $dmdcomb || $data->dmdctr !== $dmdctr)
                    && (!$selectedDrugName || !$prescriptionDrugName || $prescriptionDrugName !== $selectedDrugName)
                ) {
                    continue;
                }

                $matches[] = $this->formatPrescriptionMatch($data, $prescription, 'Current Encounter');
            }
        }

        foreach ($this->extra_prescriptions as $prescription) {
            foreach (($prescription->data_active ?? []) as $data) {
                $prescriptionDrugName = $this->normalizeDrugName($data->dm?->drug_concat());

                if (
                    ($data->dmdcomb !== $dmdcomb || $data->dmdctr !== $dmdctr)
                    && (!$selectedDrugName || !$prescriptionDrugName || $prescriptionDrugName !== $selectedDrugName)
                ) {
                    continue;
                }

                $matches[] = $this->formatPrescriptionMatch($data, $prescription, 'Previous Encounter');
            }
        }

        return collect($matches)
            ->unique('id')
            ->values()
            ->all();
    }

    private function findPrescriptionDataById(int|string $rxId): ?array
    {
        $this->loadDispensingPrescriptionRelations(true);

        return $this->findPrescriptionDataByIdFromSet($this->active_prescription, $rxId, 'Current Encounter')
            ?? $this->findPrescriptionDataByIdFromSet($this->extra_prescriptions, $rxId, 'Previous Encounter')
            ?? $this->findPrescriptionDataByIdFromSet($this->active_prescription_all, $rxId, 'Current Encounter')
            ?? $this->findPrescriptionDataByIdFromSet($this->extra_prescriptions_all, $rxId, 'Previous Encounter');
    }

    private function findPrescriptionDataByIdFromSet(iterable $prescriptions, int|string $rxId, string $source): ?array
    {
        foreach ($prescriptions as $prescription) {
            foreach (($prescription->data_active ?? $prescription->data ?? []) as $data) {
                if ((string) $data->id === (string) $rxId) {
                    return $this->formatPrescriptionMatch($data, $prescription, $source);
                }
            }
        }

        return null;
    }

    private function formatPrescriptionMatch($data, $prescription, string $source): array
    {
        $enriched = app(PrescriptionReactivationService::class)->enrichItem($data);

        return [
            'id' => $data->id,
            'source' => $source,
            'qty' => $enriched['qty_per_administration'],
            'frequency' => $data->frequency,
            'duration' => $data->duration,
            'remark' => $data->remark,
            'addtl_remarks' => $data->addtl_remarks,
            'schedule_text' => $enriched['schedule_text'],
            'days_to_cover' => $enriched['days_to_cover'],
            'computed_total_qty' => $enriched['computed_total_qty'],
            'computed_remaining_qty' => $enriched['computed_remaining_qty'],
            'cdoe_summary' => $enriched['cdoe_summary'],
            'order_type' => strtoupper((string) ($data->order_type ?? '')),
            'prescribed_by' => $data->employee?->fullname ?? $prescription->employee?->fullname ?? null,
            'updated_at' => $data->updated_at?->format('M d, Y h:i A'),
        ];
    }

    private function normalizeDrugName(?string $drugName): string
    {
        if (!$drugName) {
            return '';
        }

        $normalized = str_replace('_,', ' ', $drugName);
        $normalized = preg_replace('/\s+/', ' ', $normalized);

        return strtolower(trim($normalized));
    }

    private function resolveDrugNameFromCodes(string $dmdcomb, string $dmdctr): string
    {
        $drug = Drug::select('drug_concat')
            ->where('dmdcomb', $dmdcomb)
            ->where('dmdctr', $dmdctr)
            ->first();

        return str_replace('_,', ' ', $drug?->drug_concat ?? '');
    }

    private function findVariantStock(string $dmdcomb, string $dmdctr, string $chargeCode): ?DrugStock
    {
        $drugName = $this->resolveDrugNameFromCodes($dmdcomb, $dmdctr);

        $stocks = DrugStock::query()
            ->where('chrgcode', $chargeCode)
            ->where('loc_code', $this->location_id)
            ->where('stock_bal', '>', '0')
            ->orderBy('exp_date', 'ASC')
            ->get();

        if ($stocks->isEmpty()) {
            return null;
        }

        $exact = $stocks->first(function ($stock) use ($dmdcomb, $dmdctr) {
            return $stock->dmdcomb === $dmdcomb && $stock->dmdctr === $dmdctr;
        });
        if ($exact) {
            return $exact;
        }

        $normalizedDrugName = $this->normalizeDrugName($drugName);

        return $stocks->first(function ($stock) use ($normalizedDrugName) {
            return $this->normalizeDrugName($stock->drug_concat) === $normalizedDrugName;
        });
    }

    private function findActivePrescriptionDataMatch(string $enccode, string $dmdcomb, string $dmdctr): ?PrescriptionData
    {
        $targetDrugName = $this->normalizeDrugName($this->resolveDrugNameFromCodes($dmdcomb, $dmdctr));
        // Read through the inventory session: earlier items may have changed
        // prescription rows here before the hospital transaction commits.
        $items = PrescriptionData::on('hospital')
            ->whereIn('presc_id', Prescription::on('hospital')->where('enccode', $enccode)->select('id'))
            ->where('stat', 'A')->whereNull('archive')->with('dm')->get();

        foreach ($items as $rxData) {
            if ($rxData->dmdcomb === $dmdcomb && $rxData->dmdctr === $dmdctr) {
                return $rxData;
            }

            $rxDrugName = $this->normalizeDrugName($rxData->dm?->drug_concat());
            if ($targetDrugName && $rxDrugName === $targetDrugName) {
                return $rxData;
            }
        }

        return null;
    }

    private function fetchOrders(string $enccode): array
    {
        $udddsColumns = UdddsService::hrxoSelectColumns();
        if ($this->toecode == 'WALKN') {
            return DB::connection('hospital')->select("SELECT {$udddsColumns}, docointkey, pcchrgcod, dodate, pchrgqty, estatus, qtyissued, pchrgup, pcchrgamt, drug_concat, chrgdesc, remarks, mssikey, tx_type, prescription_data_id, qtybal, original_enccode,
                                pd.qty as rx_qty, pd.frequency as rx_frequency, pd.duration as rx_duration, pd.remark as rx_remark, pd.addtl_remarks as rx_addtl_remarks
                                FROM henctr enctr
                                INNER JOIN hospital.dbo.hrxo ON enctr.enccode = hrxo.enccode
                                INNER JOIN hdmhdr ON hdmhdr.dmdcomb = hrxo.dmdcomb AND hdmhdr.dmdctr = hrxo.dmdctr
                                INNER JOIN hcharge ON orderfrom = chrgcode
                                LEFT JOIN hpatmss ON hrxo.enccode = hpatmss.enccode
                                LEFT JOIN webapp.dbo.prescription_data pd WITH (NOLOCK) ON hrxo.prescription_data_id = pd.id
                                WHERE hrxo.hpercode = '" . $this->hpercode . "' AND enctr.toecode = 'WALKN'
                                ORDER BY dodate DESC");
        }

        return DB::connection('hospital')->select("SELECT {$udddsColumns}, docointkey, pcchrgcod, dodate, pchrgqty, estatus, qtyissued, pchrgup, pcchrgamt, drug_concat, chrgdesc, remarks, mssikey, tx_type, prescription_data_id, qtybal, original_enccode,
                            pd.qty as rx_qty, pd.frequency as rx_frequency, pd.duration as rx_duration, pd.remark as rx_remark, pd.addtl_remarks as rx_addtl_remarks
                            FROM hospital.dbo.hrxo
                            INNER JOIN hdmhdr ON hdmhdr.dmdcomb = hrxo.dmdcomb AND hdmhdr.dmdctr = hrxo.dmdctr
                            INNER JOIN hcharge ON orderfrom = chrgcode
                            LEFT JOIN hpatmss ON hrxo.enccode = hpatmss.enccode
                            LEFT JOIN webapp.dbo.prescription_data pd WITH (NOLOCK) ON hrxo.prescription_data_id = pd.id
                            WHERE hrxo.enccode = '" . $enccode . "'
                                OR hrxo.original_enccode = '" . $enccode . "'
                            ORDER BY dodate DESC");
    }

    private function fetchStocks(): array
    {
        $drugDescription = DrugDescription::fromStock('pharm_drug_stocks');
        $bindings = [$this->location_id];
        $textFilter = '';
        $chargeCodeFilter = '';
        if (!empty($this->charge_code_filter)) {
            $chargeCodeList = implode(',', array_fill(0, count($this->charge_code_filter), '?'));
            array_push($bindings, ...array_values($this->charge_code_filter));
            $chargeCodeFilter = " AND pharm_drug_stocks.chrgcode IN ($chargeCodeList)";
        }

        $genericFilter = '';
        $prescribedFirstOrder = '';
        if ($this->stockSearchMode === 'equivalence' && filled($this->rx_dmdcomb) && filled($this->rx_dmdctr)) {
            $resolver = app(DrugEquivalenceService::class);
            $group = $resolver->groupFor((string) $this->rx_dmdcomb, (string) $this->rx_dmdctr);
            $members = $group ? $resolver->members((int) $group->id) : collect();
            if ($members->isEmpty()) {
                $members = collect([(object) ['dmdcomb' => $this->rx_dmdcomb, 'dmdctr' => $this->rx_dmdctr]]);
            }
            $pairs = $members->map(function ($member) {
                $comb = str_replace("'", "''", (string) $member->dmdcomb);
                $ctr = str_replace("'", "''", (string) $member->dmdctr);
                return "(pharm_drug_stocks.dmdcomb = '{$comb}' AND pharm_drug_stocks.dmdctr = '{$ctr}')";
            });
            $genericFilter = ' AND (' . $pairs->implode(' OR ') . ')';
            $rxComb = str_replace("'", "''", (string) $this->rx_dmdcomb);
            $rxCtr = str_replace("'", "''", (string) $this->rx_dmdctr);
            $prescribedFirstOrder = "CASE WHEN pharm_drug_stocks.dmdcomb = '{$rxComb}' AND pharm_drug_stocks.dmdctr = '{$rxCtr}' THEN 0 ELSE 1 END,";
        } elseif (filled($this->generic)) {
            $textFilter = $this->buildStockTextFilter((string) $this->generic);
        }

        $limit = max(1, (int) $this->stocksDisplayCount);
        return DB::connection('hospital')->select("
            ;WITH AvailableStock AS (
                SELECT dmdcomb, dmdctr, chrgcode, loc_code, dmdprdte,
                       SUM(stock_bal) AS stock_bal, MAX(id) AS id, MIN(exp_date) AS exp_date
                FROM hospital.dbo.pharm_drug_stocks WITH (NOLOCK)
                WHERE loc_code = ? AND stock_bal > 0
                    $genericFilter
                    $chargeCodeFilter
                GROUP BY dmdcomb, dmdctr, chrgcode, loc_code, dmdprdte
            )
            SELECT TOP ($limit) pharm_drug_stocks.*, description.drug_concat,
                   c.chrgdesc, p.retail_price, p.dmselprice, p.acquisition_cost,
                   DATEDIFF(day, GETDATE(), pharm_drug_stocks.exp_date) AS days_to_expiry
            FROM AvailableStock AS pharm_drug_stocks
            INNER JOIN hcharge c ON c.chrgcode = pharm_drug_stocks.chrgcode
            INNER JOIN hdmhdrprice p ON p.dmdprdte = pharm_drug_stocks.dmdprdte
            CROSS APPLY (SELECT $drugDescription AS drug_concat) AS description
            WHERE 1 = 1 $textFilter
            ORDER BY $prescribedFirstOrder description.drug_concat, pharm_drug_stocks.id", $bindings);
    }

    private function sameEquivalenceGroup($leftComb, $leftCtr, $rightComb, $rightCtr): bool
    {
        if (! filled($leftComb) || ! filled($rightComb)) {
            return false;
        }
        $resolver = app(DrugEquivalenceService::class);
        $left = $resolver->groupFor((string) $leftComb, (string) $leftCtr);
        $right = $resolver->groupFor((string) $rightComb, (string) $rightCtr);

        return $left && $right && (int) $left->id === (int) $right->id;
    }

    private function buildStockTextFilter(string $search): string
    {
        $tokens = collect(preg_split('/\s+/', mb_strtolower(trim($search))) ?: [])
            ->map(fn($token) => trim((string) preg_replace('/[^a-z0-9.%]+/i', '', $token)))
            ->filter()->unique()->take(8);

        if ($tokens->isEmpty()) {
            return '';
        }

        $column = 'LOWER(description.drug_concat)';

        return $tokens->map(function (string $token) use ($column) {
            $patterns = [$token];

            if (preg_match('/^(\d+(?:\.\d+)?)(mcg|mg|kg|g|ml|l|iu|unit|units|meq)$/i', $token, $matches)) {
                $number = (float) $matches[1];
                $unit = strtolower($matches[2]);
                $plain = rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.');
                $twoDecimals = number_format($number, 2, '.', '');
                $patterns = [$plain . $unit, $plain . ' ' . $unit, $twoDecimals . $unit, $twoDecimals . ' ' . $unit];
            }

            $conditions = collect($patterns)->unique()->map(function (string $pattern) use ($column) {
                $escaped = str_replace(['[', '%', '_', "'"], ['[[]', '[%]', '[_]', "''"], $pattern);
                return "{$column} LIKE '%{$escaped}%'";
            });

            return '(' . $conditions->implode(' OR ') . ')';
        })->map(fn($condition) => ' AND ' . $condition)->implode('');
    }

    private function activatePrescriptionStockSearch($rxId, $label, $dmdcomb, $dmdctr, $empid): void
    {
        $this->rx_id = $rxId;
        $this->rx_dmdcomb = $dmdcomb;
        $this->rx_dmdctr = $dmdctr;
        $this->empid = $empid;
        $this->generic = (string) $label;
        $this->stockSearchMode = 'equivalence';
        $this->stockSearchPrescriptionLabel = str_replace('_,', ' ', (string) $label);
        $group = app(DrugEquivalenceService::class)->groupFor((string) $dmdcomb, (string) $dmdctr);
        $this->stockSearchGroupMemberCount = $group
            ? app(DrugEquivalenceService::class)->members((int) $group->id)->count()
            : 1;
        $this->stocksDisplayCount = 50;
    }

    private function fetchStocksForIssue($rxo): array
    {
        return app(\App\Services\Pharmacy\InventoryMutation::class)->stocksForIssue($rxo, $this->location_id);
    }

    private function logHrxoIssue($docointkey, $enccode, $hpercode, $dmdcomb, $dmdctr, $pchrgqty, $employeeid, $orderfrom, $pcchrgcod, $pchrgup, $ris, $prescription_data_id, $date, $dmdprdte): void
    {
        if ($prescription_data_id) {
            PrescriptionDataIssued::on('hospital')->create([
                'presc_data_id' => $prescription_data_id,
                'docointkey' => $docointkey,
                'qtyissued' => $pchrgqty,
            ]);
        } else {
            $rx_data = $this->findActivePrescriptionDataMatch($enccode, $dmdcomb, $dmdctr);

            if ($rx_data) {
                PrescriptionDataIssued::on('hospital')->create([
                    'presc_data_id' => $rx_data->id,
                    'docointkey' => $docointkey,
                    'qtyissued' => $pchrgqty,
                ]);

                DB::connection('hospital')->update(
                    "UPDATE hospital.dbo.hrxo SET prescription_data_id = ?, prescribed_by = ? WHERE docointkey = ?",
                    [$rx_data->id, $rx_data->entry_by, $docointkey]
                );

                $rx_data->stat = 'I';
                $rx_data->setConnection('hospital')->save();
            }
        }
    }

    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    // Queue Integration Methods
    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    private function loadQueueContext($queueId): void
    {
        $queue = PrescriptionQueue::forLocation(auth()->user()->pharm_location_id)->find($queueId);
        if ($queue) {
            $this->queueWindow ??= $queue->assigned_window ? (int) $queue->assigned_window : null;
            $this->queueId = $queue->id;
            $this->currentQueueNumber = $queue->queue_number;
            $this->currentQueueStatus = $queue->queue_status;
            $this->queueChargeSlipNo = $queue->charge_slip_no;
            $this->showQueuePanel = true;
            $this->loadQueueList();
        }
    }

    private function autoDetectQueueByEnccode(string $enccode): void
    {
        $queue = PrescriptionQueue::where('enccode', $enccode)
            ->where('location_code', auth()->user()->pharm_location_id)
            ->whereIn('queue_status', ['waiting', 'preparing', 'charging', 'ready'])
            ->whereDate('queued_at', today())
            ->first();

        if ($queue) {
            $this->queueId = $queue->id;
            $this->currentQueueNumber = $queue->queue_number;
            $this->currentQueueStatus = $queue->queue_status;
            $this->queueChargeSlipNo = $queue->charge_slip_no;
            $this->showQueuePanel = true;
        }
    }

    public function markReadyForClaiming(): void
    {
        if (!$this->requireDispensingClaim()) return;
        if (!$this->queueId) {
            $this->warning('No queue linked to this dispensing encounter.');
            return;
        }

        $queue = PrescriptionQueue::forLocation(auth()->user()->pharm_location_id)
            ->where('enccode', $this->decryptEnccode())
            ->find($this->queueId);

        if (!$queue) {
            $this->warning('No queue linked to this dispensing encounter.');
            return;
        }

        $result = app(PrescriptionQueueService::class)->updateQueueStatus(
            $queue->id,
            'ready',
            auth()->user()->employeeid,
            'Marked ready for claiming from dispensing encounter',
            expectedStatus: 'preparing',
        );

        $this->refreshQueueStatus();
        $this->loadQueueList();

        if (!$result['success']) {
            $this->error($result['message']);
            return;
        }

        $this->success("Queue {$queue->queue_number} is ready for claiming.");
    }

    public function callForPatient(): void
    {
        if (!$this->requireDispensingClaim()) return;
        if (!$this->queueId) {
            $this->warning('No queue linked to this dispensing session.');
            return;
        }

        $queue = PrescriptionQueue::find($this->queueId);
        if (!$queue || !$queue->isReady()) {
            $this->warning('Queue must be in ready status to call patient.');
            return;
        }

        DB::connection('webapp')->table('prescription_queues')
            ->where('id', $this->queueId)
            ->update(['called_at' => now()]);

        $queueService = app(PrescriptionQueueService::class);
        $queueService->logQueueAction(
            $this->queueId,
            auth()->user()->employeeid,
            'Patient called for claiming from dispensing encounter'
        );

        $queue = PrescriptionQueue::find($this->queueId);
        \App\Events\Pharmacy\QueueCalled::dispatch($queue, 'pharmacy');

        $this->success("Queue {$this->currentQueueNumber} called! Patient notified for claiming.");
    }

    public function refreshQueueStatus(): void
    {
        if (!$this->queueId) return;

        $queue = PrescriptionQueue::find($this->queueId);
        if ($queue) {
            $this->currentQueueStatus = $queue->queue_status;
            $this->currentQueueNumber = $queue->queue_number;
            $this->queueChargeSlipNo = $queue->charge_slip_no;
        }
        $this->loadQueueList();
    }

    public function toggleQueuePanel(): void
    {
        $this->showQueuePanel = !$this->showQueuePanel;
        if ($this->showQueuePanel) {
            $this->loadQueueList();
        }
    }

    public function loadQueueList(): void
    {
        $this->queueList = PrescriptionQueue::where('location_code', auth()->user()->pharm_location_id)
            ->whereDate('queued_at', $this->queueDate ?? today())
            ->forClinicFilter($this->queueClinicFilter)
            ->whereIn('queue_status', ['waiting', 'preparing', 'charging', 'ready'])
            ->with(['patient'])
            ->orderByRaw("
                CASE
                    WHEN priority = 'stat' THEN 1
                    WHEN priority = 'urgent' THEN 2
                    ELSE 3
                END
            ")
            ->orderBy('queued_at', 'asc')
            ->limit(30)
            ->get()
            ->toArray();

        $this->loadChargedQueues();
    }

    public function loadChargedQueues(): void
    {
        $this->chargedQueues = PrescriptionQueue::where('location_code', auth()->user()->pharm_location_id)
            ->whereDate('queued_at', $this->queueDate ?? today())
            ->forClinicFilter($this->queueClinicFilter)
            ->whereIn('queue_status', ['charging', 'ready'])
            ->whereNotNull('enccode')
            ->with(['patient'])
            ->orderByRaw("
                CASE
                    WHEN queue_status = 'ready' THEN 1
                    WHEN queue_status = 'charging' THEN 2
                    ELSE 3
                END
            ")
            ->orderBy('queued_at', 'asc')
            ->get()
            ->toArray();

        if ($this->queueClinicFilter !== '') {
            $this->chargedEncounters = [];
            return;
        }

        // Also load charged encounters not in queue (have charged items but no queue entry)
        $queueEnccodes = collect($this->chargedQueues)->pluck('enccode')->filter()->toArray();

        $excludeClause = '';
        $params = [auth()->user()->pharm_location_id, today()->toDateString()];

        if (!empty($queueEnccodes)) {
            $placeholders = implode(',', array_fill(0, count($queueEnccodes), '?'));
            $excludeClause = "AND hrxo.enccode NOT IN ($placeholders)";
            $params = array_merge($params, $queueEnccodes);
        }

        $this->chargedEncounters = DB::connection('hospital')->select("
            SELECT DISTINCT
                hrxo.enccode,
                hrxo.pcchrgcod,
                pt.patlast,
                pt.patfirst,
                pt.patmiddle,
                pt.hpercode,
                MAX(hrxo.dodate) as last_charge_date
            FROM hospital.dbo.hrxo WITH (NOLOCK)
            INNER JOIN hospital.dbo.hperson pt WITH (NOLOCK) ON hrxo.hpercode = pt.hpercode
            WHERE hrxo.loc_code = ?
                AND hrxo.estatus = 'P'
                AND hrxo.pcchrgcod IS NOT NULL
                AND CAST(hrxo.dodate AS DATE) = ?
                $excludeClause
            GROUP BY hrxo.enccode, hrxo.pcchrgcod, pt.patlast, pt.patfirst, pt.patmiddle, pt.hpercode
            ORDER BY MAX(hrxo.dodate) DESC
        ", $params);
    }

    public function queueSelectAndOpen($queueId): mixed
    {
        $queue = PrescriptionQueue::forLocation(auth()->user()->pharm_location_id)
            ->forClinicFilter($this->queueClinicFilter)->find($queueId);
        if (!$queue) {
            $this->error('Queue not found.');
            return null;
        }

        if (!$queue->enccode) {
            $this->error('No encounter linked to this queue.');
            return null;
        }

        // If queue is waiting, move to preparing
        if ($queue->isWaiting()) {
            $queueService = app(PrescriptionQueueService::class);
            $queueService->updateQueueStatus(
                $queue->id,
                'preparing',
                auth()->user()->employeeid,
                'Selected from dispensing encounter'
            );

            DB::connection('webapp')->table('prescription_queues')
                ->where('id', $queue->id)
                ->update([
                    'preparing_at' => now(),
                    'prepared_by' => auth()->user()->employeeid,
                ]);
        }

        $encrypted = Crypt::encrypt(str_replace(' ', '--', $queue->enccode));
        $url = route('dispensing.view.enctr', [
            'enccode' => $encrypted,
            'queue_id' => $queue->id,
            'clinic' => $this->queueClinicFilter,
            'window' => $this->queueWindow,
            'queue_date' => $this->queueDate,
        ]);

        return $this->redirect($url, navigate: false);
    }

    public function queueCallNext(): mixed
    {
        try {
            $nextQueue = app(PrescriptionQueueService::class)->claimNextQueue(
                auth()->user()->pharm_location_id, $this->queueDate ?? today(), $this->queueClinicFilter,
                $this->queueWindow, auth()->user()->employeeid,
            );
        } catch (\Exception $exception) {
            report($exception);
            $this->error('Could not call the next queue.');
            return null;
        }

        if (!$nextQueue) {
            $this->warning('No waiting queues available.');
            return null;
        }

        return $this->queueSelectAndOpen($nextQueue->id);
    }

    public function markClaimed(): void
    {
        if (!$this->requireDispensingClaim()) return;
        if (!$this->queueId || !$this->enccode) {
            $this->warning('No queue linked to this dispensing encounter.');
            return;
        }

        $queue = PrescriptionQueue::forLocation(auth()->user()->pharm_location_id)
            ->where('enccode', $this->decryptEnccode())
            ->find($this->queueId);

        if (!$queue) {
            $this->warning('No queue linked to this dispensing encounter.');
            return;
        }

        $result = app(PrescriptionQueueService::class)->updateQueueStatus(
            $queue->id,
            'dispensed',
            auth()->user()->employeeid,
            'Items claimed by patient',
            expectedStatus: 'ready',
        );

        $this->refreshQueueStatus();
        $this->loadQueueList();

        if (!$result['success']) {
            $this->error($result['message']);
            return;
        }

        $this->success("Queue {$queue->queue_number} marked as claimed.");
    }

    private function autoUpdateQueueOnIssue(): void
    {
        // Queue reads and immediate broadcasts must not prolong inventory locks.
        if (DB::connection('hospital')->transactionLevel() > 0) {
            DB::connection('hospital')->afterCommit(fn () => $this->autoUpdateQueueOnIssue());
            return;
        }
        if (!$this->queueId) return;

        $queue = PrescriptionQueue::forLocation(auth()->user()->pharm_location_id)
            ->where('enccode', $this->decryptEnccode())
            ->find($this->queueId);
        if (!$queue || $queue->isDispensed() || $queue->isCancelled()) return;

        $result = app(PrescriptionQueueService::class)->updateQueueStatus(
            $queue->id,
            'ready',
            auth()->user()->employeeid,
            'Items issued, ready for claiming',
        );

        $this->refreshQueueStatus();
        $this->loadQueueList();

        if (!$result['success']) {
            $this->warning('Items were issued. Check the queue status before calling the patient.');
        }
    }

    public function completeQueueAndReturn(): mixed
    {
        if (!$this->requireDispensingClaim()) return null;
        if (!$this->queueId) {
            $this->warning('No queue linked to this dispensing session.');
            return null;
        }

        $queue = PrescriptionQueue::find($this->queueId);
        if (!$queue) {
            $this->error('Queue not found.');
            return null;
        }

        // If not already dispensed, mark as dispensed
        if (!$queue->isDispensed()) {
            $queueService = app(PrescriptionQueueService::class);
            $result = $queueService->updateQueueStatus(
                $this->queueId,
                'dispensed',
                auth()->user()->employeeid,
                'Completed from dispensing encounter'
            );

            if ($result['success']) {
                DB::connection('webapp')->table('prescription_queues')
                    ->where('id', $this->queueId)
                    ->update([
                        'dispensed_by' => auth()->user()->employeeid,
                        'dispensed_at' => now(),
                    ]);
            }
        }

        return $this->returnToQueueController();
    }

    public function returnToQueueController(): mixed
    {
        if ($this->hpercode) $this->finishDispensing();
        return $this->redirect(route('prescriptions.queue.controller2'), navigate: false);
    }

    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    // Print Prescriptions
    // â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function openPrintPrescriptionsModal(): void
    {
        if (!$this->hasEncounter) {
            $this->warning('No encounter loaded.');
            return;
        }

        $this->printIncludeInactive = false;
        $this->printDeductIssued = true;
        $this->loadEncounterPrintItems();
        $this->showPrintModal = true;
    }

    public function updatedPrintIncludeInactive()
    {
        if ($this->showPrintModal) {
            $this->loadEncounterPrintItems();
        }
    }

    public function togglePrintItemSelection($itemId): void
    {
        if (in_array($itemId, $this->printSelectedItems)) {
            $this->printSelectedItems = array_values(array_diff($this->printSelectedItems, [$itemId]));
        } else {
            $this->printSelectedItems[] = $itemId;
        }
    }

    public function selectAllPrintItems(): void
    {
        if (count($this->printSelectedItems) === count($this->printItems)) {
            $this->printSelectedItems = [];
        } else {
            $this->printSelectedItems = array_column($this->printItems, 'id');
        }
    }

    public function printPrescriptions(): void
    {
        if (empty($this->printSelectedItems)) {
            $this->warning('Please select at least one item to print.');
            return;
        }

        $enccode = $this->decryptEnccode();

        session([
            'print_encounter_enccode' => $enccode,
            'print_encounter_items' => $this->printSelectedItems,
            'print_encounter_include_inactive' => $this->printIncludeInactive,
            'print_encounter_deduct_issued' => $this->printDeductIssued,
        ]);

        $this->dispatch('open-print-window', url: url('/dispensing/prescription/print?enccode=' . urlencode($enccode)));
    }

    private function loadEncounterPrintItems(): void
    {
        $enccode = $this->decryptEnccode();
        $statusFilter = $this->printIncludeInactive ? '' : "AND pd.stat = 'A'";

        $prescriptionItems = DB::connection('webapp')->select("
            SELECT
                pd.id, pd.dmdcomb, pd.dmdctr, pd.qty, pd.order_type, pd.entry_source, pd.qty_per_intake,
                pd.remark, pd.addtl_remarks,
                pd.frequency, pd.duration, pd.stat, dm.drug_concat
            FROM prescription_data pd
            INNER JOIN prescription rx ON pd.presc_id = rx.id
            INNER JOIN hospital.dbo.hdmhdr dm ON pd.dmdcomb = dm.dmdcomb AND pd.dmdctr = dm.dmdctr
            WHERE rx.enccode = ? {$statusFilter}
            ORDER BY pd.created_at ASC
        ", [$enccode]);

        $this->printItems = app(\App\Services\Pharmacy\PrescriptionPrintService::class)
            ->prepare($prescriptionItems)
            ->map(fn ($item) => (array) $item)
            ->all();

        $this->printSelectedItems = array_column($this->printItems, 'id');
    }

    private function logStockIssue($stock_id, $docointkey, $dmdcomb, $dmdctr, $loc_code, $chrgcode, $exp_date, $trans_qty, $unit_price, $pcchrgamt, $user_id, $hpercode, $enccode, $toecode, $pcchrgcod, $tag, $ris, $dmdprdte, $retail_price, $concat, $stock_date, $date, $active_consumption = null, $unit_cost = 0): void
    {
        $issued_drug = DrugStockIssue::create([
            'stock_id' => $stock_id,
            'docointkey' => $docointkey,
            'dmdcomb' => $dmdcomb,
            'dmdctr' => $dmdctr,
            'loc_code' => $loc_code,
            'chrgcode' => $chrgcode,
            'exp_date' => $exp_date,
            'qty' => $trans_qty,
            'pchrgup' => $unit_price,
            'pcchrgamt' => $pcchrgamt,
            'status' => 'Issued',
            'user_id' => $user_id,
            'hpercode' => $hpercode,
            'enccode' => $enccode,
            'toecode' => $toecode,
            'pcchrgcod' => $pcchrgcod,
            'ems' => $tag == 'ems' ? $trans_qty : false,
            'maip' => $tag == 'maip' ? $trans_qty : false,
            'wholesale' => $tag == 'wholesale' ? $trans_qty : false,
            'pay' => $tag == 'pay' ? $trans_qty : false,
            'opdpay' => $tag == 'opdpay' ? $trans_qty : false,
            'service' => $tag == 'service' ? $trans_qty : false,
            'caf' => $tag == 'caf' ? $trans_qty : false,
            'ris' => $ris ? true : false,
            'konsulta' => $tag == 'konsulta' ? $trans_qty : false,
            'pcso' => $tag == 'pcso' ? $trans_qty : false,
            'phic' => $tag == 'phic' ? $trans_qty : false,
            'doh_free' => $tag == 'doh_free' ? $trans_qty : false,
            'dmdprdte' => $dmdprdte,
        ]);

        $date = Carbon::parse($date)->startOfMonth()->format('Y-m-d');

        $logIdentity = [
            'loc_code' => $loc_code,
            'dmdcomb' => $dmdcomb,
            'dmdctr' => $dmdctr,
            'chrgcode' => $chrgcode,
            'unit_cost' => $unit_cost,
            'unit_price' => $retail_price,
            'consumption_id' => $active_consumption,
        ];
        app(\App\Services\Pharmacy\InventoryMutation::class)->incrementRecord(DrugStockLog::class, $logIdentity, [
            'issue_qty' => ($trans_qty),
            'wholesale' => ($issued_drug->wholesale),
            'ems' => ($issued_drug->ems),
            'maip' => ($issued_drug->maip),
            'caf' => ($issued_drug->caf),
            'ris' => ($issued_drug->ris ? 1 : 0),
            'pay' => ($issued_drug->pay),
            'service' => ($issued_drug->service),
            'konsulta' => ($issued_drug->konsulta),
            'pcso' => ($issued_drug->pcso),
            'phic' => ($issued_drug->phic),
            'opdpay' => ($issued_drug->opdpay),
            'doh_free' => ($issued_drug->doh_free),
        ]);

        $cardIdentity = [
            'chrgcode' => $chrgcode,
            'loc_code' => $loc_code,
            'dmdcomb' => $dmdcomb,
            'dmdctr' => $dmdctr,
            'exp_date' => $exp_date,
            'stock_date' => $stock_date,
            'drug_concat' => $concat,
            'dmdprdte' => $dmdprdte,
        ];
        app(\App\Services\Pharmacy\InventoryMutation::class)->incrementRecord(DrugStockCard::class, $cardIdentity, [
            'iss' => ($trans_qty),
            'bal' => -($trans_qty),
        ]);
    }
}
