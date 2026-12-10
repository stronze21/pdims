<?php

// Pure PHP and temporary files only: no autoloader, Laravel, PDO or database.
namespace Illuminate\Validation {
    class ValidationException extends \RuntimeException {
        public static function withMessages($messages) { return new self(json_encode($messages)); }
    }
}
namespace Illuminate\Support\Facades {
    class Crypt {
        public static function encryptString($value) {
            $data = base64_encode($value);
            return $data . '.' . hash_hmac('sha256', $data, 'isolated-test-key');
        }
        public static function decryptString($value) {
            $parts = explode('.', $value, 2);
            if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', $parts[0], 'isolated-test-key'), $parts[1])) throw new \RuntimeException('Invalid test ticket');
            return base64_decode($parts[0], true);
        }
    }
    class DB {
        public static $orders = [], $prescriptions = [], $transactions = 0;
        public static function connection($name) { return new \ChargeConnectionDouble; }
    }
}
namespace {
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/DispensingClaim.php';
    require dirname(__DIR__, 2) . '/app/Support/HasDispensingClaim.php';
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/InventoryMutation.php';
    use App\Services\Pharmacy\DispensingClaim;

    function ownershipCheck($condition, $message) {
        if (!$condition) throw new \RuntimeException($message);
    }
    function ownershipFailure(callable $operation) {
        try { $operation(); } catch (\Throwable $error) { return; }
        throw new \RuntimeException('Expected failure');
    }
    $claimTestSession = [];
    $claimTestService = null;
    $claimTestActor = 'user-a';
    function auth() {
        return new class { public function id() { global $claimTestActor; return $claimTestActor; } };
    }
    function session($value) {
        global $claimTestSession;
        if (is_array($value)) { $claimTestSession = array_merge($claimTestSession, $value); return; }
        if ($value === 'dispensing-claims') {
            $claims = [];
            foreach ($claimTestSession as $key => $identity) {
                if (strpos($key, 'dispensing-claims.') === 0) $claims[substr($key, 18)] = $identity;
            }
            return $claims;
        }
        return $claimTestSession[$value] ?? null;
    }
    function app($class) {
        global $claimTestService;
        ownershipCheck($class === DispensingClaim::class, 'Unexpected application dependency');
        return $claimTestService;
    }
    function report($error) {}
    class ChargeConnectionDouble {
        private $keys = [];
        private $filters = [];
        public function table($name) { ownershipCheck(in_array($name, ['hospital.dbo.hrxo', 'webapp.dbo.prescription_data as data']), 'Unexpected table'); return $this; }
        public function join(...$arguments) { return $this; }
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public function exists() {
            return (\Illuminate\Support\Facades\DB::$prescriptions[$this->filters['data.id']] ?? null) === $this->filters['encounter.hpercode'];
        }
        public function whereIn($column, $keys) { $this->keys = $keys; return $this; }
        public function pluck($column) {
            ownershipCheck($column === 'hpercode', 'Expected patient lookup');
            $rows = array_values(array_intersect_key(\Illuminate\Support\Facades\DB::$orders, array_flip($this->keys)));
            return new class($rows) {
                private $rows;
                public function __construct($rows) { $this->rows = $rows; }
                public function all() { return $this->rows; }
            };
        }
        public function transaction($operation) { \Illuminate\Support\Facades\DB::$transactions++; return $operation(); }
        public function selectOne() { throw new \RuntimeException('Charging must not acquire an SQL application lock'); }
    }
    class ClaimScreenDouble {
        use \App\Support\HasDispensingClaim;
        public $id, $hpercode, $enccode, $writes = 0, $skippedRenders = 0;
        public $order_qty = null, $selected_items = [], $queueId = null, $currentQueueStatus = null;
        protected function resetExcept(...$properties) {
            $keep = count($properties) === 1 && is_array($properties[0]) ? $properties[0] : $properties;
            foreach ((new \ReflectionClass($this))->getDefaultProperties() as $property => $value) {
                if (!in_array($property, $keep, true)) $this->$property = $value;
            }
        }
        public function resetArrayForm() { $this->resetDispensingFormExcept(['id', 'selected_items']); }
        public function resetVariadicForm() { $this->resetDispensingFormExcept('id', 'selected_items'); }
        public function skipRender() { $this->skippedRenders++; }
        public function __construct($id, $patient) { $this->id = $id; $this->hpercode = $patient; $this->enccode = 'signed-encounter-' . $patient; }
        public function enter() { $this->startDispensingClaim(); }
        public function mutate() { if (!$this->requireDispensingClaim()) return; $this->writes++; }
        public function mutateOrder($key) { if (!$this->requireDispensingClaim([$key])) return; $this->writes++; }
        public function mutatePrescription($id) { if (!$this->requireDispensingPrescription($id)) return; $this->writes++; }
    }

    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dispensing-claim-test-' . bin2hex(random_bytes(8));
    $now = 1000;
    $clock = function () use (&$now) { return $now; };
    $first = new DispensingClaim($directory, 120, $clock);
    $second = new DispensingClaim($directory, 120, $clock);
    try {
        ownershipCheck($first->claim('patient-a', 'tab-a', true), 'First tab must acquire ownership');
        ownershipCheck(!$second->claim('patient-a', 'tab-b', true), 'Second tab must not enter an active request');
        ownershipCheck($second->claim('patient-b', 'tab-b', true), 'Different patients must remain concurrent');
        $second->close();
        $now += 200;
        ownershipCheck(!$second->claim('patient-a', 'tab-b', true), 'Expiry must not admit another writer during an active request');
        ownershipCheck($first->claim('patient-a', 'tab-a'), 'The guarded writer must remain valid after nominal expiry');
        $first->close();
        ownershipCheck(!$second->claim('patient-a', 'tab-b', true), 'Closing a request must retain its logical ownership');
        ownershipCheck(!$second->release('patient-a', 'tab-b'), 'A different owner must not release a claim');
        $now += 121;
        ownershipCheck($second->claim('patient-a', 'tab-b', true), 'Expired idle ownership must be recoverable');
        $second->close();
        ownershipCheck(!$first->claim('patient-a', 'tab-a'), 'A stale tab must not resume writing');
        ownershipCheck($second->release('patient-a', 'tab-b'), 'Current owner must be able to finish');
        ownershipCheck($first->claim('patient-a', 'tab-a', true), 'Explicit retry must reacquire released ownership');
        $first->close();

        // All patients in a batch are claimed before its callback starts.
        $executed = false;
        ownershipFailure(function () use ($second, &$executed) {
            $second->forPatients(['patient-0', 'patient-a'], function () use (&$executed) { $executed = true; });
        });
        ownershipCheck(!$executed && $first->claim('patient-0', 'probe', true), 'Failed batch must release its earlier temporary claims');
        $first->release('patient-0', 'probe');
        ownershipFailure(function () use ($second) {
            $second->forPatients(['patient-c'], function () { throw new \RuntimeException('Simulated processing failure'); });
        });
        ownershipCheck($first->claim('patient-c', 'probe', true), 'Failed callbacks must release temporary ownership');
        $first->release('patient-c', 'probe');

        $claimTestService = $first;
        $screenA = new ClaimScreenDouble('component-a', 'screen-patient');
        $screenA->enter();
        ownershipCheck(!$screenA->dispensingBlocked, 'Owner screen must be enabled');
        $screenA->dehydrate();
        $claimTestService = $second;
        $screenB = new ClaimScreenDouble('component-b', 'screen-patient');
        $screenB->enter();
        ownershipCheck($screenB->dispensingBlocked, 'Competing screen must display the conflict dialog');
        $screenB->dispensingBlocked = false;
        $screenB->mutate();
        ownershipCheck($screenB->writes === 0 && $screenB->dispensingBlocked, 'Tampering with UI state must not authorize writes');
        $claimTestService = $first;
        $screenA->mutate();
        ownershipCheck($screenA->writes === 1, 'Owner write must succeed');
        $screenA->finishDispensing();
        $screenA->mutate();
        ownershipCheck($screenA->writes === 1, 'Released tabs must not continue writing');
        $claimTestService = $second;
        $screenB->claimDispensing();
        $screenB->mutate();
        ownershipCheck($screenB->writes === 1, 'Explicit retry must allow the new owner to work');
        $screenB->hpercode = 'another-patient';
        $screenB->mutate();
        ownershipCheck($screenB->writes === 1 && $screenB->dispensingBlocked, 'Changing the public patient must fail closed');
        $screenB->dehydrate();

        // Verify Livewire 3 identity access independently of Livewire 2's public id.
        $claimTestService = $first;
        $screenV3 = new class('unused', 'v3-patient') extends ClaimScreenDouble {
            public function getId() { return 'livewire-3-component'; }
        };
        $screenV3->enter();
        $screenV3->mutate();
        ownershipCheck($screenV3->writes === 1, 'Livewire 3 identity adaptation failed');
        $claimTestActor = 'user-b';
        $screenV3->mutate();
        ownershipCheck($screenV3->writes === 1 && $screenV3->dispensingBlocked, 'An authentication change must not inherit the prior user ownership');
        $screenV3->dehydrate();

        $claimTestActor = 'user-a';
        $claimTestService = $first;
        \Illuminate\Support\Facades\DB::$orders = ['charge-a' => 'billing-patient', 'charge-b' => 'other-patient'];
        $inventory = new \App\Services\Pharmacy\InventoryMutation;
        $charges = 0;
        $inventory->runCharging(["'charge-a'"], 'billing-patient', function () use (&$charges) { $charges++; });
        ownershipFailure(function () use ($inventory, &$charges) {
            $inventory->runCharging(['charge-b'], 'billing-patient', function () use (&$charges) { $charges++; });
        });
        ownershipFailure(function () use ($inventory, &$charges) {
            $inventory->runCharging(['missing'], 'billing-patient', function () use (&$charges) { $charges++; });
        });
        ownershipCheck($charges === 1 && \Illuminate\Support\Facades\DB::$transactions === 1, 'Charging must validate patient ownership before a short transaction');
        ownershipCheck($second->claim('billing-patient', 'competing-screen', true), 'Competing owner fixture failed');
        $second->close();
        ownershipFailure(function () use ($inventory, &$charges) {
            $inventory->runCharging(['charge-a'], 'billing-patient', function () use (&$charges) { $charges++; });
        });
        ownershipCheck($charges === 1 && \Illuminate\Support\Facades\DB::$transactions === 1, 'Claim conflict must stop charging before its transaction');

        $targets = new ClaimScreenDouble('target-component', 'target-patient');
        $targets->enter();
        \Illuminate\Support\Facades\DB::$orders = ['own-order' => 'target-patient', 'foreign-order' => 'other-patient'];
        $targets->mutateOrder('foreign-order');
        ownershipCheck($targets->writes === 0 && $targets->dispensingBlocked, 'Foreign order must not be editable');
        $targets->mutateOrder('own-order');
        ownershipCheck($targets->writes === 1, 'Owned patient order must remain editable');
        \Illuminate\Support\Facades\DB::$prescriptions = [1 => 'target-patient', 2 => 'other-patient'];
        $targets->mutatePrescription(2);
        ownershipCheck($targets->writes === 1 && $targets->dispensingBlocked, 'Foreign prescription must not be editable');
        $targets->mutatePrescription(1);
        ownershipCheck($targets->writes === 2, 'Owned patient prescription must remain editable');
        $targets->dehydrate();

        // Refresh both tabs: only the former owner may resume, with a fresh token.
        $claimTestService = $first;
        $beforeReload = new ClaimScreenDouble('reload-owner', 'reload-patient');
        $beforeReload->enter();
        $beforeReload->dehydrate();
        $claimTestService = $second;
        $blockedBeforeReload = new ClaimScreenDouble('reload-other', 'reload-patient');
        $blockedBeforeReload->enter();
        $blockedBeforeReload->dehydrate();
        $blockedReload = new ClaimScreenDouble('reload-other-new', 'reload-patient');
        $blockedReload->enter();
        ownershipCheck(!$blockedReload->resumeDispensingClaim('reload-other'), 'Refreshing a blocked tab must not take ownership');
        $blockedReload->dehydrate();
        $claimTestService = $first;
        $ownerReload = new ClaimScreenDouble('reload-owner-new', 'reload-patient');
        $ownerReload->enter();
        ownershipCheck($ownerReload->dispensingBlocked, 'New page initially needs to hand off the previous lease');
        ownershipCheck($ownerReload->resumeDispensingClaim('reload-owner'), 'The owning tab must resume immediately on refresh');
        $ownerReload->mutate();
        ownershipCheck($ownerReload->writes === 1, 'Reloaded owner must be able to write');
        $ownerReload->dehydrate();
        $beforeReload->mutate();
        ownershipCheck($beforeReload->writes === 0, 'Previous page token must be fenced after reload');
        $claimTestService = $second;
        $blockedReload->mutate();
        ownershipCheck($blockedReload->writes === 0, 'Other refreshed tab must remain blocked');
        ownershipCheck(!$blockedReload->resumeDispensingClaim('reload-owner'), 'A previous handoff must not be replayable');
        ownershipCheck(!$blockedReload->resumeDispensingClaim('component-a'), 'Another patient identity cannot be resumed');
        $claimTestActor = 'user-b';
        $otherActor = new ClaimScreenDouble('reload-other-actor', 'reload-patient');
        $otherActor->enter();
        ownershipCheck(!$otherActor->resumeDispensingClaim('reload-owner-new'), 'Another user must not inherit a reload claim');
        $otherActor->dehydrate();
        $claimTestActor = 'user-a';

        // A still-running old request must block handoff until its file guard closes.
        $claimTestService = $first;
        $busyOwner = new ClaimScreenDouble('busy-owner', 'busy-patient');
        $busyOwner->enter();
        $claimTestService = $second;
        $busyReload = new ClaimScreenDouble('busy-reload', 'busy-patient');
        $busyReload->enter();
        ownershipCheck(!$busyReload->resumeDispensingClaim('busy-owner'), 'Reload must not interrupt a running mutation');
        $busyReload->dehydrate();
        $claimTestService = $first;
        $busyOwner->dehydrate();
        $claimTestService = $second;
        ownershipCheck($busyReload->claimDispensing(), 'Explicit retry must complete the deferred reload handoff');
        $busyReload->dehydrate();

        $claimTestService = $first;
        $abandoned = new ClaimScreenDouble('abandoned-owner', 'abandoned-patient');
        $abandoned->enter(); $abandoned->dehydrate();
        $claimTestService = $second;
        $survivor = new ClaimScreenDouble('remaining-tab', 'abandoned-patient');
        $survivor->enter();
        ownershipCheck(!$survivor->refreshDispensingClaim(), 'Polling must not steal an active owner');
        $survivor->dehydrate();
        $now += 121;
        ownershipCheck($survivor->refreshDispensingClaim(), 'Remaining tab must automatically recover an expired abandoned claim');
        $survivor->mutate();
        ownershipCheck($survivor->writes === 1, 'Recovered tab must be able to work');
        $survivor->finishDispensing();
        ownershipCheck(!$survivor->refreshDispensingClaim(), 'Finish dispensing must not automatically reacquire access');
        ownershipCheck($survivor->claimDispensing(), 'An explicit retry must resume after finishing');
        $survivor->dehydrate();

        $claimTestService = $first;
        $lost = new ClaimScreenDouble('lost-tab', 'recovery-patient');
        $lost->enter(); $lost->dehydrate();
        $claimTestService = $second;
        $recovering = new ClaimScreenDouble('only-tab', 'recovery-patient');
        $recovering->enter();
        ownershipCheck($recovering->dispensingBlocked, 'Fresh tab must not take an active claim automatically');
        ownershipCheck($recovering->recoverDispensingClaim(), 'Explicit recovery must fence an older tab in the same session');
        $recovering->dehydrate();
        $claimTestService = $first;
        $lost->mutate();
        ownershipCheck($lost->writes === 0, 'Recovered old tab must lose write access');
        $lost->dehydrate();
        $claimTestActor = 'another-user';
        $intruder = new ClaimScreenDouble('other-user-tab', 'recovery-patient');
        $intruder->enter();
        ownershipCheck(!$intruder->recoverDispensingClaim(), 'Recovery must not transfer another user claim');
        $intruder->dehydrate();
        $claimTestActor = 'user-a';
        $claimTestService = $second;
        $recovering->mutate();
        $claimTestService = $first;
        $busyRecovery = new ClaimScreenDouble('busy-recovery', 'recovery-patient');
        $busyRecovery->enter();
        ownershipCheck(!$busyRecovery->recoverDispensingClaim(), 'Recovery must not interrupt a guarded write request');
        $busyRecovery->dehydrate();
        $claimTestService = $second;
        $recovering->dehydrate();

        $claimTestService = $first;
        $closedOwner = new ClaimScreenDouble('auto-closed-owner', 'automatic-patient');
        $closedOwner->enter(); $closedOwner->dehydrate();
        $claimTestService = $second;
        $firstSurvivor = new ClaimScreenDouble('auto-first-survivor', 'automatic-patient');
        $firstSurvivor->enter(); $firstSurvivor->dehydrate();
        $secondSurvivor = new ClaimScreenDouble('auto-second-survivor', 'automatic-patient');
        $secondSurvivor->enter();
        ownershipCheck($firstSurvivor->autoRecoverDispensingClaim('auto-closed-owner'), 'A remaining tab must automatically hand off the closed page token');
        $firstSurvivor->dehydrate();
        ownershipCheck(!$secondSurvivor->autoRecoverDispensingClaim('auto-closed-owner'), 'A simultaneous recovery must not chase or replace the new owner');
        $secondSurvivor->dehydrate();
        $claimTestService = $first;
        $closedOwner->mutate();
        ownershipCheck($closedOwner->writes === 0, 'Automatically recovered old page must be fenced');
        $closedOwner->dehydrate();
        $claimTestActor = 'another-user';
        $foreignAuto = new ClaimScreenDouble('auto-other-user', 'automatic-patient');
        $foreignAuto->enter();
        ownershipCheck(!$foreignAuto->autoRecoverDispensingClaim('auto-first-survivor'), 'Automatic recovery must not override another user');
        $foreignAuto->dehydrate();
        $claimTestActor = 'user-a';

        $claimTestService = $first;
        $staleOwner = new ClaimScreenDouble('known-stale-owner', 'classification-patient');
        $staleOwner->enter(); $staleOwner->dehydrate();
        $claimTestService = $second;
        $checking = new ClaimScreenDouble('classification-survivor', 'classification-patient');
        $checking->enter();
        ownershipCheck(!$checking->dispensingForeignClaim, 'Known same-login stale claim must not be classified as a foreign conflict');
        ownershipCheck($checking->recoverDispensingClaim(true), 'Automatic fallback must find the actual older same-session owner');
        $checking->dehydrate();
        $claimTestActor = 'different-user';
        $foreign = new ClaimScreenDouble('classification-foreign', 'classification-patient');
        $foreign->enter();
        ownershipCheck($foreign->dispensingForeignClaim, 'An active claim outside the current user must still be shown as a conflict');
        ownershipCheck(!$foreign->recoverDispensingClaim(true), 'Automatic fallback must not override another user');
        $foreign->dehydrate();
        $claimTestActor = 'user-a';
        $claimTestService = $first;
        $older = new ClaimScreenDouble('race-older', 'race-patient');
        $older->enter(); $older->dehydrate();
        $claimTestService = $second;
        $waiting = new ClaimScreenDouble('race-waiting', 'race-patient');
        $waiting->enter(); $waiting->dehydrate();
        $newWinner = new ClaimScreenDouble('race-winner', 'race-patient');
        $newWinner->enter();
        ownershipCheck($newWinner->recoverDispensingClaim(true), 'First recovery fixture must succeed');
        $newWinner->dehydrate();
        ownershipCheck(!$waiting->recoverDispensingClaim(true), 'Automatic fallback must not chase an owner acquired after this page opened');
        $waiting->dehydrate();

        $claimTestService = $first;
        $heartbeatOwner = new ClaimScreenDouble('heartbeat-owner', 'heartbeat-patient');
        $heartbeatOwner->enter(); $heartbeatOwner->dehydrate();
        ownershipCheck($heartbeatOwner->refreshDispensingClaim(), 'Owner heartbeat must renew access');
        ownershipCheck($heartbeatOwner->skippedRenders === 1, 'Unchanged heartbeat must not redraw the dispensing page');
        $heartbeatOwner->dehydrate();
        $claimTestService = $second;
        $heartbeatWaiter = new ClaimScreenDouble('heartbeat-waiter', 'heartbeat-patient');
        $heartbeatWaiter->enter(); $heartbeatWaiter->dehydrate();
        ownershipCheck(!$heartbeatWaiter->refreshDispensingClaim(), 'Active owner remains protected on heartbeat');
        ownershipCheck($heartbeatWaiter->skippedRenders === 1, 'Unchanged blocked heartbeat must not redraw the page');
        $heartbeatWaiter->dehydrate();
        $now += 121;
        ownershipCheck($heartbeatWaiter->refreshDispensingClaim(), 'Expired claim should recover on heartbeat');
        ownershipCheck($heartbeatWaiter->skippedRenders === 1, 'Actual access state changes must render so controls update');
        $heartbeatWaiter->dehydrate();

        $claimTestService = $first;
        $formOwner = new ClaimScreenDouble('form-reset-owner', 'form-reset-patient');
        $formOwner->enter();
        foreach (['resetArrayForm', 'resetVariadicForm'] as $resetMethod) {
            $formOwner->order_qty = 7;
            $formOwner->selected_items = ['keep-selection'];
            $formOwner->queueId = 42;
            $formOwner->currentQueueStatus = 'ready';
            $message = $formOwner->dispensingClaimMessage;
            $predecessors = $formOwner->dispensingClaimPredecessors;
            $formOwner->$resetMethod();
            ownershipCheck($formOwner->order_qty === null, 'Form quantities must still reset');
            ownershipCheck(!$formOwner->dispensingBlocked && !$formOwner->dispensingForeignClaim, 'Item entry must not reset owned access to blocked');
            ownershipCheck($formOwner->queueId === 42 && $formOwner->currentQueueStatus === 'ready', 'Item entry must preserve queue context');
            ownershipCheck($formOwner->selected_items === ['keep-selection'] && $formOwner->hpercode === 'form-reset-patient', 'Reset must preserve selection and encounter');
            ownershipCheck($formOwner->dispensingClaimMessage === $message && $formOwner->dispensingClaimPredecessors === $predecessors, 'Reset must preserve all ownership UI state');
            $formOwner->mutate();
            ownershipCheck($formOwner->writes === 1, 'Owner must continue without recovery after form reset');
        }
        $formOwner->dehydrate();
        $claimTestService = $second;
        $claimTestActor = 'other-user';
        $blockedForm = new ClaimScreenDouble('blocked-form-reset', 'form-reset-patient');
        $blockedForm->enter(); $blockedForm->resetArrayForm();
        ownershipCheck($blockedForm->dispensingBlocked && $blockedForm->dispensingForeignClaim, 'Reset must preserve a real ownership conflict');
        $blockedForm->mutate();
        ownershipCheck($blockedForm->writes === 0, 'Reset cannot authorize a blocked tab');
        $blockedForm->dehydrate();
        $claimTestActor = 'user-a';

        $claimTestService = $first;
        $ticketOwner = new ClaimScreenDouble('ticket-owner', 'ticket-patient');
        $ticketOwner->enter();
        $ticket = $ticketOwner->dispensingResumeTicket;
        ownershipCheck(is_string($ticket) && $ticket !== '', 'Owned tabs must receive a recovery ticket');
        $ticketOwner->resetArrayForm();
        ownershipCheck($ticketOwner->dispensingResumeTicket === $ticket, 'Form reset must preserve the recovery ticket');
        $ticketOwner->dehydrate();
        unset($claimTestSession['dispensing-claims.ticket-owner']);
        $claimTestService = $second;
        $ticketReload = new ClaimScreenDouble('ticket-reloaded', 'ticket-patient');
        $ticketReload->enter();
        ownershipCheck($ticketReload->resumeDispensingTicket($ticket), 'Refresh must restore ownership without the prior component session entry');
        ownershipCheck($ticketReload->dispensingResumeTicket !== $ticket, 'Refresh must rotate the recovery ticket');
        $ticketReload->dehydrate();
        $ticketReplayer = new ClaimScreenDouble('ticket-replayer', 'ticket-patient');
        $ticketReplayer->enter();
        ownershipCheck(!$ticketReplayer->resumeDispensingTicket($ticket), 'Old refresh tickets must not be replayable');
        ownershipCheck(!$ticketReplayer->resumeDispensingTicket($ticket . 'tampered'), 'Tampered tickets must fail closed');
        $ticketReplayer->dehydrate();
        $claimTestActor = 'different-user';
        $foreignTicket = new ClaimScreenDouble('foreign-ticket', 'ticket-patient');
        $foreignTicket->enter();
        ownershipCheck(!$foreignTicket->resumeDispensingTicket($ticketReload->dispensingResumeTicket), 'Tickets must not transfer access to another actor');
        $foreignTicket->dehydrate();
        $claimTestActor = 'user-a';
        $claimTestService = $first;
        $expiredAction = new ClaimScreenDouble('idle-action-owner', 'idle-action-patient');
        $expiredAction->enter(); $expiredAction->dehydrate();
        $now += 121;
        $expiredAction->mutate();
        ownershipCheck($expiredAction->writes === 1, 'With no polling an idle tab must safely revalidate and acquire free access on action');
        $expiredAction->dehydrate();

        file_put_contents($directory . DIRECTORY_SEPARATOR . hash('sha256', 'CORRUPT') . '.json', 'invalid-json');
        ownershipFailure(function () use ($first) { $first->claim('corrupt', 'tab', true); });
        echo "PASS: shared-host exclusion, independent patients, expiry fencing, stale tabs, release/retry, batch cleanup, server-side UI guards, both component identities, corrupt storage (no database).\n";
    } finally {
        $first->close(); $second->close();
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) unlink($file);
        if (is_dir($directory)) rmdir($directory);
    }
}
