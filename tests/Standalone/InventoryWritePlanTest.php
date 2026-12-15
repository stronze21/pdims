<?php

// Standalone integration doubles: no autoloader, framework, PDO or real database.
namespace Illuminate\Support\Facades {
    final class DB { public static $current; public static function connection($name) { if ($name !== 'hospital') throw new \LogicException('Unexpected connection'); return self::$current; } }
}
namespace Illuminate\Validation { final class ValidationException extends \RuntimeException { public static function withMessages($data) { return new self(json_encode($data)); } } }
namespace Illuminate\Database { class QueryException extends \RuntimeException { public $errorInfo = []; } }
namespace PlanTest {
    function check($ok, $message) { if (!$ok) throw new \RuntimeException($message); }
    function rejects($callback) { try { $callback(); } catch (\Throwable $e) { return; } throw new \RuntimeException('Expected transaction to fail'); }
    final class Connection {
        public $depth = 0, $rows = [], $trace = [], $next = 1000, $afterStockLock = null, $afterCreationLock = null, $failSummary = false;
        public function transactionLevel() { return $this->depth; }
        public function getDriverName() { return 'sqlsrv'; }
        public function transaction($work) {
            $before = $this->rows; $this->depth++;
            try { return $work(); } catch (\Throwable $e) { $this->rows = $before; throw $e; } finally { $this->depth--; }
        }
        public function selectOne($sql, $bindings = []) {
            check($this->depth > 0 && str_contains($sql, 'sp_getapplock'), 'Unexpected application lock');
            $this->trace[] = 'app:' . ($bindings[0] ?? 'legacy');
            if ($this->afterCreationLock && str_contains($bindings[0] ?? '', 'create-')) { $hook = $this->afterCreationLock; $this->afterCreationLock = null; $hook(); }
            return (object) ['result' => 0];
        }
        public function table($name) { return new Query(substr(strrchr('.' . $name, '.'), 1)); }
        public function select($sql, $params) {
            check(str_contains($sql, 'FROM hospital.dbo.pharm_drug_stocks'), 'Unexpected stock fetch');
            [$medicine, $counter, $fund, $location, $date] = $params;
            $ids = array_slice($params, 5); $result = [];
            foreach ($this->rows['pharm_drug_stocks'] as $row) {
                if ($row['dmdcomb'] != $medicine || $row['dmdctr'] != $counter || $row['chrgcode'] != $fund || $row['loc_code'] != $location || $row['exp_date'] <= $date || $row['stock_bal'] <= 0) continue;
                if ($ids && !in_array((string) $row['id'], array_map('strval', $ids), true)) continue;
                $result[] = (object) $row;
            }
            usort($result, fn ($a, $b) => strcmp($a->exp_date, $b->exp_date) ?: $a->id <=> $b->id);
            return $result;
        }
        public function update($sql, $bindings) {
            if (str_contains($sql, 'SET stock_bal = stock_bal - ?')) {
                [$quantity, $id, $minimum] = $bindings; $this->trace[] = 'deduct:' . $id;
                if ($this->rows['pharm_drug_stocks'][$id]['stock_bal'] < $minimum) return 0;
                $this->rows['pharm_drug_stocks'][$id]['stock_bal'] -= $quantity; return 1;
            }
            preg_match('/UPDATE hospital\.dbo\.(\w+)/', $sql, $table);
            preg_match_all('/\[(\w+)\] = COALESCE/', $sql, $columns);
            $id = $bindings[count($bindings) - 1]; $this->trace[] = 'update:' . $table[1] . ':' . $id;
            check(isset($this->rows[$table[1]][$id]), 'Atomic update missed its record');
            foreach ($columns[1] as $index => $column) $this->rows[$table[1]][$id][$column] = ($this->rows[$table[1]][$id][$column] ?? 0) + $bindings[$index];
            if ($this->failSummary) { $this->failSummary = false; throw new \RuntimeException('Summary write deadlock', 1205); }
            return 1;
        }
    }
    #[\AllowDynamicProperties]
    final class Row {
        public function __construct(public $table, array $attributes, public $exists) { foreach ($attributes as $column => $value) $this->$column = $value; }
        public function getTable() { return 'hospital.dbo.' . $this->table; }
        public function getKey() { return $this->id; }
        public function newQuery() { return new Query($this->table, true); }
        public function usesTimestamps() { return false; }
        public function save() {
            $db = \Illuminate\Support\Facades\DB::$current;
            if (!$this->exists) { $this->id = $db->next++; $db->trace[] = 'insert:' . $this->table . ':' . $this->id; }
            $data = get_object_vars($this); unset($data['table'], $data['exists']);
            $db->rows[$this->table][$this->id] = $data; $this->exists = true;
        }
    }
    final class Query {
        private $id, $locked = false, $filters = [];
        public function __construct(private $table, private $asModel = false) {}
        public function where($column, $operator, $value = null) {
            if ($value === null) { $value = $operator; $operator = '='; }
            if ($column === 'id') $this->id = $value;
            $this->filters[] = [$column, $operator, $value]; return $this;
        }
        public function whereKey($id) { return $this->where('id', $id); }
        public function orderBy($column) { return $this; }
        public function lockForUpdate() { $this->locked = true; return $this; }
        public function get($columns) {
            $result = [];
            foreach (\Illuminate\Support\Facades\DB::$current->rows[$this->table] ?? [] as $row) {
                $match = true;
                foreach ($this->filters as [$column, $operator, $value]) if ($operator === '=' ? $row[$column] != $value : $row[$column] <= $value) $match = false;
                if ($match) $result[] = (object) $row;
            }
            return $result;
        }
        public function first() {
            $db = \Illuminate\Support\Facades\DB::$current;
            check($this->locked && $this->id !== null && $db->depth > 0, 'Rows must be locked by individual ID inside transaction');
            $db->trace[] = 'lock:' . $this->table . ':' . $this->id;
            if ($this->table === 'pharm_drug_stocks' && $db->afterStockLock) { $hook = $db->afterStockLock; $db->afterStockLock = null; $hook(); }
            $data = $db->rows[$this->table][$this->id] ?? null;
            if (!$data) return null;
            return $this->table === 'pharm_drug_stocks' && !$this->asModel ? (object) $data : new Row($this->table, $data, true);
        }
        public function firstOrNew($identity) {
            $db = \Illuminate\Support\Facades\DB::$current;
            foreach ($db->rows[$this->table] ?? [] as $row) {
                $match = true;
                foreach ($identity as $column => $value) if (!array_key_exists($column, $row) || $row[$column] != $value) $match = false;
                if ($match) return new Row($this->table, $row, true);
            }
            return new Row($this->table, $identity, false);
        }
    }
    final class Logs { public static function on($name) { return new Query('pharm_drug_stock_logs'); } }
    final class Cards { public static function on($name) { return new Query('pharm_drug_stock_cards'); } }
}
namespace App\Models\Pharmacy\Drugs {
    final class DrugStock {
        public static function where(...$arguments) { return (new \PlanTest\Query('pharm_drug_stocks'))->where(...$arguments); }
        public static function on($name) { return new \PlanTest\Query('pharm_drug_stocks'); }
    }
}
namespace {
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/InventoryWritePlan.php';
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/InventoryMutation.php';
    $db = new \PlanTest\Connection; \Illuminate\Support\Facades\DB::$current = $db;
    $inventory = new \App\Services\Pharmacy\InventoryMutation;
    $base = ['dmdctr' => 1, 'chrgcode' => 'FUND', 'loc_code' => '1', 'exp_date' => '2099-01-01', 'stock_bal' => 20,
        'retail_price' => 10, 'drug_concat' => 'MED', 'dmdnost' => 1, 'strecode' => 'S', 'formcode' => 'F', 'rtecode' => 'R',
        'brandname' => '', 'dmdrem' => '', 'dmdrxot' => '', 'gencode' => 'G', 'dmdprdte' => 'PRICE'];
    foreach ([10 => 'A', 2 => 'B', 99 => 'A'] as $id => $medicine) $db->rows['pharm_drug_stocks'][$id] = array_merge($base, ['id' => $id, 'dmdcomb' => $medicine]);
    $db->rows['pharm_drug_stocks'][99]['exp_date'] = '2099-02-01';
    $a = (object) ['dmdcomb' => 'A', 'dmdctr' => 1, 'orderfrom' => 'FUND', 'pchrgqty' => 3, 'ris' => false];
    $b = (object) ['dmdcomb' => 'B', 'dmdctr' => 1, 'orderfrom' => 'FUND', 'pchrgqty' => 2, 'ris' => false];
    $identityA = ['loc_code' => '1', 'dmdcomb' => 'A', 'dmdctr' => 1, 'chrgcode' => 'FUND'];
    $identityB = array_merge($identityA, ['dmdcomb' => 'B']);
    foreach (['pharm_drug_stock_logs' => [40 => $identityA, 3 => $identityB], 'pharm_drug_stock_cards' => [4 => $identityA, 12 => $identityB]] as $table => $rows) {
        foreach ($rows as $id => $identity) $db->rows[$table][$id] = array_merge($identity, ['id' => $id, 'issue_qty' => 5, 'iss' => 0, 'bal' => 20]);
    }
    $db->rows['pharm_drug_stock_logs'][40]['unit_price'] = 10;
    $inventory->runForOrders(['Z', 'A'], function () use ($inventory, $db, $a, $b, $identityA, $identityB) {
        $inventory->reserveStock([$a, $b], '1');
        $stockLocks = array_values(array_filter($db->trace, fn ($line) => str_starts_with($line, 'lock:')));
        \PlanTest\check($stockLocks === ['lock:pharm_drug_stocks:2', 'lock:pharm_drug_stocks:10'], 'Stock IDs were not prelocked in numeric order');
        $selected = $inventory->stocksForIssue($a, '1');
        \PlanTest\check(count($selected) === 1 && $selected[0]->id === 10, 'Issue fetch escaped the planned batches');
        foreach ([[$a, $identityA, 10, 3], [$b, $identityB, 2, 2]] as [$order, $identity, $id, $quantity]) {
            $inventory->deductStock($id, $quantity);
            $inventory->incrementRecord(\PlanTest\Logs::class, $identity, ['issue_qty' => $quantity]);
            $inventory->incrementRecord(\PlanTest\Cards::class, $identity, ['iss' => $quantity, 'bal' => -$quantity]);
        }
        $inventory->incrementRecord(\PlanTest\Logs::class, array_merge($identityA, ['unit_price' => 10]), ['issue_qty' => 1]);
        \PlanTest\check(!array_filter($db->trace, fn ($line) => str_starts_with($line, 'update:')), 'Summary was written before the final phase');
        \PlanTest\rejects(fn () => $inventory->deductStock(99, 1));
    });
    $locks = array_values(array_filter($db->trace, fn ($line) => str_starts_with($line, 'lock:')));
    \PlanTest\check($locks === ['lock:pharm_drug_stocks:2', 'lock:pharm_drug_stocks:10', 'lock:pharm_drug_stock_logs:3', 'lock:pharm_drug_stock_logs:40', 'lock:pharm_drug_stock_cards:4', 'lock:pharm_drug_stock_cards:12'], 'Stock/log/card lock phases changed');
    \PlanTest\check($db->rows['pharm_drug_stock_logs'][40]['issue_qty'] === 9, 'Repeated summary deltas were lost');
    \PlanTest\check($db->rows['pharm_drug_stock_cards'][4]['bal'] === 17, 'Atomic card balance incorrect');
    $before = $db->rows; $executions = 0;
    \PlanTest\rejects(function () use ($inventory, $a, $identityA, &$executions) {
        $inventory->runForOrders(['failed'], function () use ($inventory, $a, $identityA, &$executions) {
            $executions++; $inventory->reserveStock([$a], '1'); $inventory->deductStock(10, 1);
            $inventory->incrementRecord(\PlanTest\Logs::class, $identityA, ['issue_qty' => 100]);
            throw new \RuntimeException('Failure after writes', 1205);
        });
    });
    \PlanTest\check($db->rows === $before && $executions === 1, 'Failure replayed callback or retained writes');
    $db->trace = [];
    $inventory->runForOrders(['next'], function () {});
    \PlanTest\check(!array_filter($db->trace, fn ($line) => str_starts_with($line, 'update:')), 'Rolled-back plan leaked into next transaction');
    // Reverse order input must produce the same concrete stock-lock order.
    $db->trace = [];
    $inventory->runForOrders(['reverse'], function () use ($inventory, $a, $b) { $inventory->reserveStock([$b, $a], '1'); });
    \PlanTest\check(array_values(array_filter($db->trace, fn ($line) => str_starts_with($line, 'lock:'))) === ['lock:pharm_drug_stocks:2', 'lock:pharm_drug_stocks:10'], 'Order input changed stock lock order');
    // A failure in the final summary phase must also undo stock deductions and
    // discard the completed plan without replaying application callbacks.
    $before = $db->rows; $db->failSummary = true; $executions = 0;
    \PlanTest\rejects(function () use ($inventory, $a, $identityA, &$executions) {
        $inventory->runForOrders(['flush-failure'], function () use ($inventory, $a, $identityA, &$executions) {
            $executions++; $inventory->reserveStock([$a], '1'); $inventory->deductStock(10, 1);
            $inventory->incrementRecord(\PlanTest\Logs::class, $identityA, ['issue_qty' => 1]);
        });
    });
    \PlanTest\check($db->rows === $before && $executions === 1, 'Summary failure did not roll back the complete issuance');
    $db->trace = [];
    $inventory->runForOrders(['after-flush-failure'], function () {});
    \PlanTest\check(!array_filter($db->trace, fn ($line) => str_starts_with($line, 'update:')), 'Failed summary plan leaked');
    // Missing records acquire all creation gates before any inserts, and aliases
    // that resolve to an existing row after the gate must not create duplicates.
    $missing = array_merge($identityA, ['loc_code' => 'NEW']); $db->trace = [];
    $inventory->runForOrders(['new-records'], function () use ($inventory, $missing) {
        $inventory->incrementRecord(\PlanTest\Cards::class, $missing, ['rec' => 2, 'bal' => 2]);
        $inventory->incrementRecord(\PlanTest\Logs::class, $missing, ['issue_qty' => 2, 'ems' => null]);
    });
    $creation = array_values(array_filter($db->trace, fn ($line) => str_contains($line, 'app:pdims-pharmacy-create-')));
    $sorted = $creation; sort($sorted, SORT_STRING);
    \PlanTest\check(count($creation) === 2 && $creation === $sorted, 'Creation gates are not globally ordered');
    $insertPositions = array_keys(array_filter($db->trace, fn ($line) => str_starts_with($line, 'insert:')));
    $gatePositions = array_keys(array_filter($db->trace, fn ($line) => str_contains($line, 'app:pdims-pharmacy-create-')));
    \PlanTest\check(max($gatePositions) < min($insertPositions), 'Inserted a record before acquiring all creation gates');
    $late = array_merge($identityA, ['loc_code' => 'LATE']);
    $db->afterCreationLock = function () use ($db, $late) { $db->rows['pharm_drug_stock_logs'][500] = array_merge($late, ['id' => 500, 'issue_qty' => 5]); };
    $inventory->runForOrders(['late-record'], function () use ($inventory, $late) { $inventory->incrementRecord(\PlanTest\Logs::class, $late, ['issue_qty' => 2]); });
    \PlanTest\check($db->rows['pharm_drug_stock_logs'][500]['issue_qty'] === 7, 'Missing record was not rechecked after creation lock');
    $expiryPlan = new \App\Services\Pharmacy\InventoryWritePlan;
    $expiryPlan->selectStocks('expiry', [(object) ['id' => 1, 'exp_date' => '2099-02-01', 'stock_bal' => 4], (object) ['id' => 9, 'exp_date' => '2099-01-01', 'stock_bal' => 2]], 4);
    \PlanTest\check($expiryPlan->groups['expiry']['ids'] === ['9', '1'] && \App\Services\Pharmacy\InventoryWritePlan::sortedIds(array_keys($expiryPlan->stocks)) === ['1', '9'], 'Numeric lock order must preserve expiry-based consumption');
    // A concurrent stock change after candidate selection must fail before
    // deductions, rather than selecting an unlocked replacement batch.
    $before = $db->rows; $db->trace = []; $startedDeduction = false;
    $db->afterStockLock = function () use ($db) { $db->rows['pharm_drug_stocks'][10]['stock_bal'] = 0; };
    \PlanTest\rejects(function () use ($inventory, $a, &$startedDeduction) {
        $inventory->runForOrders(['changed-stock'], function () use ($inventory, $a, &$startedDeduction) {
            $inventory->reserveStock([$a], '1'); $startedDeduction = true; $inventory->deductStock(10, 1);
        });
    });
    \PlanTest\check(!$startedDeduction && $db->rows === $before, 'Changed stock escaped pre-write validation');
    // Plan returns without exceeding any batch or crediting the full return twice.
    $issue1 = (object) ['qty' => 2, 'chrgcode' => 'FUND', 'exp_date' => $base['exp_date'], 'stock' => (object) $db->rows['pharm_drug_stocks'][10]];
    $issue2 = clone $issue1; $issue2->qty = 7;
    $order = (object) ['dmdcomb' => 'A', 'dmdctr' => 1, 'pchrgup' => 10];
    $balance = $db->rows['pharm_drug_stocks'][10]['stock_bal'];
    $inventory->runForOrders(['return'], function () use ($inventory, $issue1, $issue2, $order) {
        $returns = $inventory->planReturns([$issue1, $issue2], 5, $order, '1');
        \PlanTest\check(array_column($returns, 'quantity') === [2.0, 3.0], 'Return allocation exceeded batch quantities');
        \PlanTest\check($returns[0]['stock'] === $returns[1]['stock'], 'Repeated return targets must share the locked model');
        foreach ($returns as $return) { $return['stock']->stock_bal += $return['quantity']; $return['stock']->save(); }
    });
    \PlanTest\check($db->rows['pharm_drug_stocks'][10]['stock_bal'] == $balance + 5, 'Multi-batch return lost or duplicated stock');
    \PlanTest\check(\App\Services\Pharmacy\InventoryWritePlan::sortedIds(['10', '2', '9223372036854775807']) === ['2', '10', '9223372036854775807'], 'Large IDs lost precision');
    \PlanTest\rejects(fn () => \App\Services\Pharmacy\InventoryWritePlan::allocateReturns([$issue1], 3));
    echo "PASS: whole-operation stock/log/card lock ordering, bounded stock selection, atomic grouped deltas, rollback cleanup, no callback replay and multi-batch returns (PHP doubles only).\n";
}
