<?php

namespace App\Support;

use App\Services\Pharmacy\DispensingClaim;

trait HasDispensingClaim
{
    public $dispensingBlocked = true;
    public $dispensingContext = '';
    public $dispensingResumeTicket = '';
    public $dispensingForeignClaim = false;
    public $dispensingClaimPredecessors = [];
    public $dispensingClaimMessage = 'This patient is being dispensed by another user.';

    /** Clear form input without resetting the encounter or its ownership/UI context. */
    protected function resetDispensingFormExcept(...$properties)
    {
        $keep = count($properties) === 1 && is_array($properties[0]) ? $properties[0] : $properties;
        $context = [
            'dispensingBlocked', 'dispensingForeignClaim', 'dispensingClaimPredecessors', 'dispensingClaimMessage', 'dispensingResumeTicket', 'dispensingContext',
            'code', 'enccode', 'hpercode', 'location_id', 'encounter', 'toecode', 'mssikey', 'tacode',
            'encdate', 'diagtext', 'patlast', 'patfirst', 'patmiddle', 'wardname', 'rmname', 'billstat',
            'hasEncounter', 'can_add_items', 'is_walkin_linked_encounter', 'resolved_walkin_enccode',
            'take_home_mgh_label', 'uddds_ready', 'queueId', 'queueClinicFilter', 'queueDate', 'queueWindow',
            'currentQueueNumber', 'currentQueueStatus', 'queueChargeSlipNo', 'showQueuePanel',
            'queueList', 'chargedQueues', 'chargedEncounters',
        ];
        foreach ($context as $property) if (property_exists($this, $property)) $keep[] = $property;
        $this->resetExcept(array_values(array_unique($keep)));
    }

    private function dispensingClaimId()
    {
        return method_exists($this, 'getId') ? $this->getId() : $this->id;
    }

    private function dispensingClaimIdentity()
    {
        $identity = session('dispensing-claims.' . $this->dispensingClaimId());
        if (!$identity && $this->dispensingContext) {
            $identity = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($this->dispensingContext), true, 512, JSON_THROW_ON_ERROR);
        }
        if (!$identity || ($identity['actor'] ?? '') !== (string) auth()->id()
            || !hash_equals($identity['encounter'], hash('sha256', (string) $this->enccode))
            || (string) $identity['patient'] !== (string) $this->hpercode) {
            throw new \RuntimeException('Dispensing identity changed. Reload this page.');
        }
        return $identity;
    }

    protected function startDispensingClaim()
    {
        $identity = [
            'patient' => (string) $this->hpercode,
            'actor' => (string) auth()->id(),
            'encounter' => hash('sha256', (string) $this->enccode),
            // Both applications use hospital.dbo.pharm_users. Ownership is by
            // authenticated user, not by browser tab or component instance.
            'owner' => 'pharmacy-user:' . hash('sha256', (string) auth()->id()),
            'entered_at' => microtime(true),
            'ever_owned' => false,
        ];
        $this->dispensingContext = \Illuminate\Support\Facades\Crypt::encryptString(json_encode($identity, JSON_THROW_ON_ERROR));
        session(['dispensing-claims.' . $this->dispensingClaimId() => $identity]);
        $this->claimDispensing();
    }

    public function claimDispensing()
    {
        return $this->checkDispensingClaim(true);
    }

    // Compatibility for pages opened before ownership changed from tabs to users.
    public function resumeDispensingTicket($unused = null) { return $this->claimDispensing(); }
    public function resumeDispensingClaim($unused = null) { return $this->claimDispensing(); }
    public function autoRecoverDispensingClaim($unused = null) { return $this->claimDispensing(); }
    public function recoverDispensingClaim($automatic = false) { return $this->claimDispensing(); }

    public function refreshDispensingClaim()
    {
        $allowed = $this->checkDispensingClaim(true);
        if (method_exists($this, 'skipRender')) $this->skipRender();
        return $allowed;
    }

    private function checkDispensingClaim($acquire)
    {
        try {
            // Retain signed patient/encounter validation without exclusive ownership.
            $this->dispensingClaimIdentity();
            $this->dispensingBlocked = false;
            $this->dispensingForeignClaim = false;
            $this->dispensingClaimMessage = '';
            return true;
        } catch (\Throwable $error) {
            report($error);
            $this->dispensingBlocked = true;
            $this->dispensingClaimMessage = 'Dispensing identity changed. Reload this page.';
            return false;
        }
    }

    protected function requireDispensingClaim(array $orderKeys = [])
    {
        // Never trust the public UI flag; validate the signed patient context.
        if (!$this->checkDispensingClaim(true)) return false;
        if ($orderKeys) {
            $keys = array_values(array_unique(array_map(function ($key) { return trim((string) $key, "'\""); }, $orderKeys)));
            $patients = \Illuminate\Support\Facades\DB::connection('hospital')->table('hospital.dbo.hrxo')->whereIn('docointkey', $keys)->pluck('hpercode')->all();
            if (count($patients) !== count($keys) || count(array_filter($patients, function ($patient) { return trim((string) $patient) !== trim((string) $this->hpercode); }))) {
                $this->dispensingBlocked = true;
                $this->dispensingClaimMessage = 'A selected order does not belong to this patient. Reload the page.';
                return false;
            }
        }
        return true;
    }

    // Compatibility for an already-open page: finishing no longer restricts access.
    public function finishDispensing() { return $this->claimDispensing(); }

    protected function requireDispensingPrescription($id)
    {
        if (!$this->requireDispensingClaim()) return false;
        $belongs = \Illuminate\Support\Facades\DB::connection('hospital')
            ->table('webapp.dbo.prescription_data as data')
            ->join('webapp.dbo.prescription as rx', 'rx.id', '=', 'data.presc_id')
            ->join('hospital.dbo.henctr as encounter', 'encounter.enccode', '=', 'rx.enccode')
            ->where('data.id', $id)->where('encounter.hpercode', $this->hpercode)->exists();
        if (!$belongs) {
            $this->dispensingBlocked = true;
            $this->dispensingClaimMessage = 'The prescription does not belong to this patient. Reload the page.';
        }
        return $belongs;
    }

    public function dehydrate()
    {
        app(DispensingClaim::class)->close();
    }
}

