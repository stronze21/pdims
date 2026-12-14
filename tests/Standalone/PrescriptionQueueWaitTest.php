<?php

// Pure doubles: no framework bootstrap, Composer, PDO or database connections.
namespace Illuminate\Database\Eloquent\Factories { trait HasFactory {} }
namespace Illuminate\Database\Eloquent {
    trait SoftDeletes {}
    #[\AllowDynamicProperties]
    class Model {
        public static function __callStatic($name, $args) {
            if ($name !== 'forLocation') throw new \RuntimeException('Unexpected model method');
            return new \WaitTest\Query;
        }
    }
}
namespace WaitTest {
    final class Day {
        public $tomorrow = false;
        public function copy() { return clone $this; }
        public function addDay() { $this->tomorrow = true; return $this; }
    }
    final class Time {
        public function __construct(public $minutes) {}
        public function diffInMinutes($other) { return $other->minutes - $this->minutes; }
    }
    final class Rows {
        public function avg($callback) {
            if (!Query::$durations) return null;
            $values = [];
            foreach (Query::$durations as $minutes) {
                $row = new \App\Models\Pharmacy\Prescriptions\PrescriptionQueue;
                $row->queued_at = new Time(0);
                $row->dispensed_at = new Time($minutes);
                $values[] = $callback($row);
            }
            return array_sum($values) / count($values);
        }
    }
    final class Query {
        public static $ahead = 0, $durations = [], $counts = 0, $loads = 0;
        public $range = [], $active = false, $completed = false;
        public function whereIn($column, $values) {
            check($column === 'queue_status' && $values === ['waiting', 'preparing', 'charging'], 'Active statuses changed');
            $this->active = true;
            return $this;
        }
        public function where($column, $operator, $value = null) {
            if ($column === 'queue_status') $this->completed = $operator === 'dispensed';
            else {
                check($column === 'queued_at' && $value instanceof Day, 'Unexpected date bound');
                $this->range[$operator] = $value->tomorrow;
            }
            return $this;
        }
        public function whereNotNull($column) { check($column === 'dispensed_at', 'Completion filter changed'); return $this; }
        private function checkRange() { check($this->range === ['>=' => false, '<' => true], 'Must select exactly today'); }
        public function count() { $this->checkRange(); check($this->active, 'Count must include all active statuses'); self::$counts++; return self::$ahead; }
        public function get($columns) {
            $this->checkRange();
            check($this->completed && $columns === ['queued_at', 'dispensed_at'], 'Only duration fields should be loaded');
            self::$loads++;
            return new Rows;
        }
    }
    function check($ok, $message) { if (!$ok) throw new \RuntimeException($message); }
}
namespace {
    function today() { return new \WaitTest\Day; }
    require dirname(__DIR__, 2) . '/app/Models/Pharmacy/Prescriptions/PrescriptionQueue.php';
    foreach ([
        [0, [], 'normal', 5],
        [2, [], 'normal', 30],
        [3, [10.9, 20.9], 'normal', 45],
        [3, [10.9, 20.9], 'stat', 14],
        [3, [10.9, 20.9], 'urgent', 27],
        [100, [20], 'normal', 180],
    ] as [$ahead, $durations, $priority, $expected]) {
        \WaitTest\Query::$ahead = $ahead;
        \WaitTest\Query::$durations = $durations;
        \WaitTest\Query::$counts = \WaitTest\Query::$loads = 0;
        $actual = \App\Models\Pharmacy\Prescriptions\PrescriptionQueue::estimateWaitTime('1', $priority);
        \WaitTest\check($actual == $expected, "Wait estimate changed: expected $expected, got $actual");
        \WaitTest\check(\WaitTest\Query::$counts === 1 && \WaitTest\Query::$loads === 1, 'Expected two queries per estimate');
    }
    echo "PASS: normal/stat/urgent estimates, duration rounding, fallback, bounds and two-query budget (PHP doubles only).\n";
}
