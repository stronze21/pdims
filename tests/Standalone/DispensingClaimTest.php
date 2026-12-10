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

    $claimTestService = new DispensingClaim('unused-no-files-created');
    $first = $claimTestService;
    $second = new DispensingClaim('unused-no-files-created');
    ownershipCheck($first->claim('patient-one', 'user-a', true), 'First user can access patient');
    ownershipCheck($second->claim('patient-one', 'user-b', true), 'Second user can access same patient immediately');
    ownershipCheck(!$second->foreignClaim('patient-one', []), 'No exclusive patient owner');
    $a = new ClaimScreenDouble('a', 'patient-one');
    $a->enter();
    $claimTestActor = 'user-b';
    $b = new ClaimScreenDouble('b', 'patient-one');
    $b->enter(); $b->mutate();
    ownershipCheck(!$b->dispensingBlocked && $b->writes === 1, 'Other user can dispense same patient');
    $claimTestSession['dispensing-claims.b']['released'] = true;
    $b->mutate();
    ownershipCheck($b->writes === 2, 'Legacy finished access cannot block dispensing');
    $b->finishDispensing(); $b->mutate();
    ownershipCheck($b->writes === 3, 'Old Finish action cannot restrict access');
    $claimTestActor = 'user-a'; $a->mutate();
    ownershipCheck($a->writes === 1, 'First user still has access');
    $batchRuns = 0;
    $first->forPatients(['patient-one'], function () use ($second, &$batchRuns) {
        $second->forPatients(['patient-one'], function () use (&$batchRuns) { $batchRuns++; });
    });
    ownershipCheck($batchRuns === 1, 'Overlapping batches are not excluded by patient ownership');
    $claimTestActor = 'user-b';
    \Illuminate\Support\Facades\DB::$orders = ['correct' => 'patient-one', 'wrong' => 'patient-two'];
    $b->mutateOrder('correct'); $before = $b->writes;
    $b->mutateOrder('wrong'); $b->mutateOrder('missing');
    ownershipCheck($b->writes === $before, 'Wrong-patient and missing orders remain rejected');
    \Illuminate\Support\Facades\DB::$prescriptions = [1 => 'patient-one', 2 => 'patient-two'];
    $b->mutatePrescription(1); $before = $b->writes;
    $b->mutatePrescription(2);
    ownershipCheck($b->writes === $before, 'Wrong-patient prescriptions remain rejected');
    unset($claimTestSession['dispensing-claims.b']);
    $b->mutate();
    ownershipCheck($b->writes === $before + 1, 'Signed context survives missing session entry');
    $b->hpercode = 'patient-two'; $before = $b->writes; $b->mutate();
    ownershipCheck($b->writes === $before && $b->dispensingBlocked, 'Patient tampering remains rejected');
    $b->hpercode = 'patient-one'; $claimTestActor = 'user-c'; $b->mutate();
    ownershipCheck($b->writes === $before, 'Actor tampering remains rejected');
    ownershipFailure(function () use ($first) { $first->forPatients([''], function () {}); });
    echo "PASS: shared patient access, overlapping batches, legacy release compatibility and signed patient/order/prescription validation (no database).\n";
}
