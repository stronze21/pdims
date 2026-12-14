<?php

// Run directly with PHP. No Composer, Laravel bootstrap, PDO or database access.
namespace QueueTest {
    final class State {
        public static $db, $existing = null, $failEstimate = false, $failInsert = false;
        public static $created = [], $events = [];
        public static function reset() {
            self::$db = new Connection;
            self::$existing = null;
            self::$failEstimate = self::$failInsert = false;
            self::$created = self::$events = [];
        }
        public static function check($ok, $message) {
            if (!$ok) throw new \RuntimeException($message);
        }
    }
    final class Clock { public function toDateString() { return '2026-12-14'; } }
    final class Connection {
        public $depth = 0, $commits = 0, $rollbacks = 0, $lockResult = 0, $locked = false;
        public function beginTransaction() { State::check(!$this->depth, 'Nested transaction'); $this->depth = 1; }
        public function getDriverName() { return 'sqlsrv'; }
        public function selectOne($sql, $bindings) {
            State::check($this->depth === 1 && str_contains($sql, 'sp_getapplock'), 'Lock must belong to transaction');
            $this->locked = $this->lockResult >= 0;
            return (object) ['result' => $this->lockResult];
        }
        public function commit() { $this->commits++; $this->depth = 0; $this->locked = false; }
        public function rollBack() { $this->rollbacks++; $this->depth = 0; $this->locked = false; State::$created = []; }
    }
    final class Query {
        public function where(...$args) { return $this; }
        public function whereDate(...$args) { return $this; }
        public function lockForUpdate() { State::check(State::$db->locked, 'Duplicate check requires queue lock'); return $this; }
        public function first() { return State::$existing; }
        public function value($column) {
            State::check(State::$db->depth === 0, 'Hospital clinic read held a webapp transaction');
            State::$events[] = 'clinic';
            return 'MED';
        }
    }
}
namespace Illuminate\Support\Facades {
    final class DB {
        public static function connection($name) {
            \QueueTest\State::check($name === 'webapp', 'Unexpected connection');
            return \QueueTest\State::$db;
        }
    }
    final class Log { public static function error($error) {} }
}
namespace App\Models\Record\Encounters {
    final class OpdLog { public static function where(...$args) { return new \QueueTest\Query; } }
}
namespace App\Models\Pharmacy\Prescriptions {
    final class PrescriptionQueue {
        public static function estimateWaitTime(...$args) {
            \QueueTest\State::check(\QueueTest\State::$db->depth === 0, 'Wait estimate held a transaction');
            if (\QueueTest\State::$failEstimate) throw new \RuntimeException('Estimate unavailable');
            \QueueTest\State::$events[] = 'estimate';
            return 25;
        }
        public static function where(...$args) { return new \QueueTest\Query; }
        public static function generateQueueNumber(...$args) {
            \QueueTest\State::check(\QueueTest\State::$db->locked, 'Number allocated without lock');
            return ['queue_number' => 'RX001', 'sequence_number' => 1];
        }
        public static function create($values) {
            \QueueTest\State::check(\QueueTest\State::$db->locked, 'Insert without queue lock');
            if (\QueueTest\State::$failInsert) throw new \RuntimeException('Insert failed');
            \QueueTest\State::$created[] = $values;
            return (object) array_merge(['id' => 1], $values);
        }
    }
    final class PrescriptionQueueLog {
        public static function create($values) {
            \QueueTest\State::check(\QueueTest\State::$db->locked, 'Queue log outside transaction');
        }
    }
}
namespace {
    function now() { return new \QueueTest\Clock; }
    function today() { return new \QueueTest\Clock; }
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/PrescriptionQueueService.php';
    $service = new \App\Services\Pharmacy\PrescriptionQueueService;
    $data = ['prescription_id' => 1, 'enccode' => 'fixture', 'hpercode' => 'fixture', 'location_code' => '1'];
    \QueueTest\State::reset();
    $result = $service->createQueue($data);
    \QueueTest\State::check($result['success'] && \QueueTest\State::$db->commits === 1
        && count(\QueueTest\State::$created) === 1 && \QueueTest\State::$db->depth === 0,
        'Successful queue must commit and release locks');
    \QueueTest\State::check(\QueueTest\State::$created[0]['estimated_wait_minutes'] === 25
        && \QueueTest\State::$created[0]['clinic_code'] === 'MED', 'Advisory data lost');

    \QueueTest\State::reset();
    \QueueTest\State::$existing = (object) ['id' => 9];
    $result = $service->createQueue($data);
    \QueueTest\State::check($result['success'] && $result['queue']->id === 9
        && !\QueueTest\State::$created && \QueueTest\State::$db->commits === 1, 'Duplicate queue created');

    \QueueTest\State::reset();
    \QueueTest\State::$failEstimate = true;
    $result = $service->createQueue($data);
    \QueueTest\State::check(!$result['success'] && \QueueTest\State::$db->rollbacks === 0
        && \QueueTest\State::$db->depth === 0, 'Pre-transaction failure rolled back an unrelated transaction');

    \QueueTest\State::reset();
    \QueueTest\State::$failInsert = true;
    $result = $service->createQueue($data);
    \QueueTest\State::check(!$result['success'] && \QueueTest\State::$db->rollbacks === 1
        && !\QueueTest\State::$created && !\QueueTest\State::$db->locked, 'Failed insert did not release lock');

    \QueueTest\State::reset();
    \QueueTest\State::$db->lockResult = -1;
    $result = $service->createQueue($data);
    \QueueTest\State::check(!$result['success'] && \QueueTest\State::$db->rollbacks === 1
        && !\QueueTest\State::$created, 'Lock timeout created a queue');

    \QueueTest\State::reset();
    $result = $service->createQueue([]);
    \QueueTest\State::check(!$result['success'] && !\QueueTest\State::$events
        && \QueueTest\State::$db->rollbacks === 0, 'Invalid request performed queue work');
    echo "PASS: queue advisory reads precede locks, duplicate reuse, commit, rollback, lock timeout and validation (PHP doubles only).\n";
}
