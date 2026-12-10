<?php

namespace App\Support;

use App\Services\Pharmacy\DispensingClaim;

trait HasDispensingClaim
{
    public $dispensingBlocked = true;
    public $dispensingResumeTicket = '';
    public $dispensingForeignClaim = false;
    public $dispensingClaimPredecessors = [];
    public $dispensingClaimMessage = 'This patient is already being dispensed in another tab or by another user.';

    /** Clear form input without resetting the encounter or its ownership/UI context. */
    protected function resetDispensingFormExcept(...$properties)
    {
        $keep = count($properties) === 1 && is_array($properties[0]) ? $properties[0] : $properties;
        $context = [
            'dispensingBlocked', 'dispensingForeignClaim', 'dispensingClaimPredecessors', 'dispensingClaimMessage', 'dispensingResumeTicket',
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
        if (!$identity || ($identity['actor'] ?? '') !== (string) auth()->id()
            || !hash_equals($identity['encounter'], hash('sha256', (string) $this->enccode))
            || (string) $identity['patient'] !== (string) $this->hpercode) {
            throw new \RuntimeException('Dispensing identity changed. Reload this page.');
        }
        return $identity;
    }

    protected function startDispensingClaim()
    {
        foreach ((array) session('dispensing-claims') as $id => $previous) {
            if (is_array($previous) && ($previous['actor'] ?? '') === (string) auth()->id()
                && ($previous['patient'] ?? '') === (string) $this->hpercode) $this->dispensingClaimPredecessors[] = (string) $id;
        }
        session(['dispensing-claims.' . $this->dispensingClaimId() => [
            'patient' => (string) $this->hpercode,
            'actor' => (string) auth()->id(),
            'encounter' => hash('sha256', (string) $this->enccode),
            'owner' => bin2hex(random_bytes(32)),
            'entered_at' => microtime(true),
            'ever_owned' => false,
        ]]);
        $this->claimDispensing();
    }

    public function claimDispensing()
    {
        return $this->checkDispensingClaim(true);
    }

    public function resumeDispensingTicket($ticket)
    {
        try {
            $identity = $this->dispensingClaimIdentity();
            if (!is_string($ticket) || strlen($ticket) > 8192) return false;
            $saved = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($ticket), true, 512, JSON_THROW_ON_ERROR);
            if (($saved['actor'] ?? null) !== $identity['actor'] || ($saved['patient'] ?? null) !== $identity['patient']
                || !is_string($saved['owner'] ?? null)) return false;
            if (!app(DispensingClaim::class)->resume($identity['patient'], $saved['owner'], $identity['owner'])) return false;
            unset($identity['resume_owner'], $identity['released']);
            session(['dispensing-claims.' . $this->dispensingClaimId() => $identity]);
            return $this->checkDispensingClaim(false);
        } catch (\Throwable $error) { return false; }
    }

    /** Automatic recovery targets one observed predecessor; never scan newer owners. */
    public function autoRecoverDispensingClaim($previousComponent)
    {
        $before = [$this->dispensingBlocked, $this->dispensingForeignClaim, $this->dispensingClaimMessage];
        try { return $this->performAutoRecoverDispensingClaim($previousComponent); }
        finally {
            if (true && $before === [$this->dispensingBlocked, $this->dispensingForeignClaim, $this->dispensingClaimMessage]
                && method_exists($this, 'skipRender')) $this->skipRender();
        }
    }

    private function performAutoRecoverDispensingClaim($previousComponent)
    {
        try {
            $identity = $this->dispensingClaimIdentity();
            if ($identity['released'] ?? false) return false;
            $previous = is_string($previousComponent) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $previousComponent)
                ? session('dispensing-claims.' . $previousComponent) : null;
            if (!$previous || ($previous['actor'] ?? '') !== $identity['actor']
                || ($previous['patient'] ?? '') !== $identity['patient']
                || $previousComponent === $this->dispensingClaimId()) return false;
            if (!app(DispensingClaim::class)->resume($identity['patient'], $previous['owner'], $identity['owner'])) return false;
            unset($identity['resume_owner']);
            session(['dispensing-claims.' . $this->dispensingClaimId() => $identity]);
            return $this->checkDispensingClaim(false);
        } catch (\Throwable $error) { report($error); return false; }
    }

    /** Explicit, fenced recovery of an older tab in this authenticated session. */
    public function recoverDispensingClaim($automatic = false)
    {
        $before = [$this->dispensingBlocked, $this->dispensingForeignClaim, $this->dispensingClaimMessage];
        try { return $this->performRecoverDispensingClaim($automatic); }
        finally {
            if ($automatic && $before === [$this->dispensingBlocked, $this->dispensingForeignClaim, $this->dispensingClaimMessage]
                && method_exists($this, 'skipRender')) $this->skipRender();
        }
    }

    private function performRecoverDispensingClaim($automatic = false)
    {
        $saved = session('dispensing-claims.' . $this->dispensingClaimId());
        if ($automatic && ($saved['released'] ?? false)) return false;
        if ($this->claimDispensing()) return true;
        try {
            $identity = $this->dispensingClaimIdentity();
            $claims = app(DispensingClaim::class);
            foreach ((array) session('dispensing-claims') as $previous) {
                if (!is_array($previous) || ($previous['actor'] ?? '') !== $identity['actor']
                    || ($previous['patient'] ?? '') !== $identity['patient']) continue;
                if ($automatic && (($previous['ever_owned'] ?? true) === false
                    || ($previous['owned_at'] ?? 0) > ($identity['entered_at'] ?? 0))) continue;
                foreach (array_unique(array_filter([$previous['resume_owner'] ?? null, $previous['owner'] ?? null])) as $owner) {
                    if ($owner === $identity['owner']) continue;
                    // resume compares the saved token under the request guard.
                    // It cannot overwrite an unrelated owner's claim or an active request.
                    if ($claims->resume($identity['patient'], $owner, $identity['owner'])) {
                        unset($identity['resume_owner'], $identity['released']);
                        session(['dispensing-claims.' . $this->dispensingClaimId() => $identity]);
                        return $this->checkDispensingClaim(false);
                    }
                }
            }
            $this->dispensingClaimMessage = 'Access is still held by another session or a request is processing. Recovery cannot override it. Wait for it to finish, then try again.';
        } catch (\Throwable $error) {
            report($error);
            $this->dispensingClaimMessage = 'Access could not be recovered safely. Reload the page or contact support.';
        }
        $this->dispensingBlocked = true;
        return false;
    }

    public function resumeDispensingClaim($previousComponent)
    {
        try {
            $identity = $this->dispensingClaimIdentity();
            $previous = is_string($previousComponent) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $previousComponent)
                ? session('dispensing-claims.' . $previousComponent) : null;
            if ($previous && $previousComponent !== $this->dispensingClaimId()
                && ($previous['actor'] ?? '') === $identity['actor']
                && ($previous['patient'] ?? '') === $identity['patient']
                && ($previous['encounter'] ?? '') === $identity['encounter']) {
                // Retain the predecessor for an explicit retry if its last request is still running.
                $identity['resume_owner'] = $previous['resume_owner'] ?? $previous['owner'];
                session(['dispensing-claims.' . $this->dispensingClaimId() => $identity]);
            }
            return $this->claimDispensing();
        } catch (\Throwable $error) {
            report($error);
            $this->dispensingBlocked = true;
            return false;
        }
    }

    public function refreshDispensingClaim()
    {
        $before = [$this->dispensingBlocked, $this->dispensingForeignClaim, $this->dispensingClaimMessage];
        $identity = session('dispensing-claims.' . $this->dispensingClaimId());
        if ($identity['released'] ?? false) {
            $this->dispensingBlocked = true;
            if (method_exists($this, 'skipRender')) $this->skipRender();
            return false;
        }
        // Rejected claims never extend another owner's expiry. Recover an idle
        // abandoned claim on polling, but never replay a dispensing operation.
        $owned = $this->checkDispensingClaim(true);
        if ($before === [$this->dispensingBlocked, $this->dispensingForeignClaim, $this->dispensingClaimMessage]
            && method_exists($this, 'skipRender')) $this->skipRender();
        return $owned;
    }

    private function checkDispensingClaim($acquire)
    {
        try {
            $identity = $this->dispensingClaimIdentity();
            $claims = app(DispensingClaim::class);
            $owned = $acquire && isset($identity['resume_owner'])
                ? $claims->resume($identity['patient'], $identity['resume_owner'], $identity['owner']) : false;
            if (!$owned) $owned = $claims->claim($identity['patient'], $identity['owner'], $acquire);
            if ($owned && (isset($identity['resume_owner']) || isset($identity['released']))) {
                unset($identity['resume_owner'], $identity['released']);
                session(['dispensing-claims.' . $this->dispensingClaimId() => $identity]);
            }
            $this->dispensingBlocked = !$owned;
            $this->dispensingForeignClaim = false;
            if ($owned) {
                if (($identity['ticket_owner'] ?? null) !== $identity['owner']) {
                    $identity['ticket'] = \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
                        'actor' => $identity['actor'], 'patient' => $identity['patient'], 'owner' => $identity['owner'],
                    ], JSON_THROW_ON_ERROR));
                    $identity['ticket_owner'] = $identity['owner'];
                }
                $this->dispensingResumeTicket = $identity['ticket'];
                $identity['ever_owned'] = true;
                $identity['owned_at'] = $identity['owned_at'] ?? microtime(true);
                session(['dispensing-claims.' . $this->dispensingClaimId() => $identity]);
            } else {
                $known = [];
                foreach ((array) session('dispensing-claims') as $other) {
                    if (is_array($other) && ($other['actor'] ?? '') === $identity['actor']
                        && ($other['patient'] ?? '') === $identity['patient']) {
                        foreach (['owner', 'resume_owner'] as $field) if (isset($other[$field])) $known[] = $other[$field];
                    }
                }
                $this->dispensingForeignClaim = $claims->foreignClaim($identity['patient'], $known);
            }
            $this->dispensingClaimMessage = 'This page does not currently own dispensing access. If you closed or refreshed your previous tab, choose Recover my access. Access held by another user remains protected.';
            return $owned;
        } catch (\Throwable $error) {
            report($error);
            $this->dispensingBlocked = true;
            $this->dispensingClaimMessage = 'Dispensing access could not be verified. Reload the page or contact support.';
            return false;
        }
    }

    protected function requireDispensingClaim(array $orderKeys = [])
    {
        $saved = session('dispensing-claims.' . $this->dispensingClaimId());
        if ($saved['released'] ?? false) { $this->dispensingBlocked = true; return false; }
        // Never trust the public UI flag. Recheck ownership under a request-long
        // file guard before every mutation, including directly invoked methods.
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

    public function finishDispensing()
    {
        try {
            $identity = $this->dispensingClaimIdentity();
            app(DispensingClaim::class)->release($identity['patient'], $identity['owner']);
            $identity['released'] = true;
            session(['dispensing-claims.' . $this->dispensingClaimId() => $identity]);
        } finally {
            $this->dispensingBlocked = true;
            $this->dispensingClaimMessage = 'Dispensing access released. Choose Recover my access to continue.';
        }
    }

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

