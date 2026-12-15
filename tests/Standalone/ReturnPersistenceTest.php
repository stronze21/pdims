<?php

// In-memory doubles only. No Composer, framework bootstrap, PDO or real database.
namespace Illuminate\Support\Facades {
    class DB {
        public static $db;
        public static function connection($name) {
            if ($name !== 'hospital') throw new \RuntimeException('Unexpected connection');
            return self::$db;
        }
    }
}
namespace Illuminate\Validation {
    class ValidationException extends \RuntimeException {
        public static function withMessages($messages) { return new self(json_encode($messages)); }
    }
}
namespace ReturnTest {
    function check($ok, $message) { if (!$ok) throw new \RuntimeException($message); }
    class Connection {
        public $depth = 0, $rows = [], $failure, $callbacks = 0, $verified = false;
        public function transactionLevel() { return $this->depth; }
        public function getDriverName() { return 'sqlsrv'; }
        public function transaction($operation) {
            $before = $this->rows; $this->depth++;
            try {
                $result = $operation();
                if ($this->failure === 'commit') throw new \RuntimeException('Commit failed');
                return $result;
            } catch (\Throwable $error) { $this->rows = $before; throw $error; }
            finally { $this->depth--; }
        }
        public function selectOne($sql, $bindings) {
            check(strpos($sql, 'sp_getapplock') !== false && $this->depth === 1, 'Unexpected lock query');
            return (object) ['result' => 0];
        }
        public function table($table) { return new Query($this, substr(strrchr('.'.$table, '.'), 1)); }
        public function update($sql, $bindings) {
            check(strpos($sql, 'UPDATE hospital.dbo.pharm_drug_stock_logs') === 0, 'Unexpected summary query');
            if ($this->failure === 'summary') throw new \RuntimeException('Summary failed');
            $this->rows['pharm_drug_stock_logs'][0]['return_qty'] += $bindings[0];
            // Simulate a write path that silently leaves patient state inconsistent.
            if ($this->failure === 'charge-restored') $this->rows['hrxo'][0]['pcchrgamt'] = 101.29;
            if ($this->failure === 'receipt-lost') $this->rows['hrxoreturn'] = [];
            return 1;
        }
    }
    class Query {
        private $filters = [];
        public function __construct(private $db, private $table) {}
        public function where($column, $value) { $this->filters[$column] = $value; return $this; }
        public function whereKey($id) { return $this->where('id', $id); }
        public function whereDate($column, $value) { return $this->where($column, $value); }
        public function lockForUpdate() { check($this->db->depth === 1, 'Lock outside transaction'); return $this; }
        private function matches($row) {
            foreach ($this->filters as $column => $value) {
                $actual = $row[$column] ?? null;
                if ($actual instanceof \DateTimeInterface) $actual = $actual->format('Y-m-d');
                if ($actual != $value) return false;
            }
            return true;
        }
        public function first() {
            foreach ($this->db->rows[$this->table] ?? [] as $row) if ($this->matches($row)) {
                return $this->table === 'hrxo' ? (object)$row : new Record($this->db, $this->table, $row);
            }
            return null;
        }
        public function count() { return count(array_filter($this->db->rows[$this->table] ?? [], fn($row) => $this->matches($row))); }
        public function insert($fields) {
            if ($this->db->failure === 'insert') return false;
            $this->db->rows[$this->table][] = $fields; return true;
        }
        public function update($fields) {
            if ($this->db->failure === 'charge-update') return 0;
            $count = 0;
            foreach ($this->db->rows[$this->table] as &$row) if ($this->matches($row)) { $row = array_merge($row, $fields); $count++; }
            return $count;
        }
        public function firstOrNew($identity) {
            foreach ($this->db->rows[$this->table] ?? [] as $row) {
                if (!array_diff_assoc($identity, $row)) return new Record($this->db, $this->table, $row);
            }
            throw new \RuntimeException('Unexpected summary creation');
        }
    }
    #[\AllowDynamicProperties]
    class Record {
        public $exists = true;
        public function __construct(private $db, private $table, array $fields) {
            foreach ($fields as $key => $value) $this->$key = $value;
        }
        public function getConnection() { return $this->db; }
        public function getTable() { return $this->table; }
        public function getKey() { return $this->id; }
        public function newQuery() { return new Query($this->db, $this->table); }
        public function usesTimestamps() { return false; }
        public function save() {
            if ($this->db->failure === 'inventory-save') return false;
            $row = $this->table === 'pharm_drug_stocks'
                ? ['id' => 1, 'stock_bal' => $this->stock_bal]
                : ['id' => 1, 'qty' => $this->qty, 'returned_qty' => $this->returned_qty];
            $this->db->rows[$this->table][0] = $row; return true;
        }
    }
    class Logs {
        public static function on($name) { return \Illuminate\Support\Facades\DB::connection($name)->table('pharm_drug_stock_logs'); }
    }
}
namespace {
    require dirname(__DIR__, 2).'/app/Services/Pharmacy/InventoryWritePlan.php';
    require dirname(__DIR__, 2).'/app/Services/Pharmacy/InventoryMutation.php';
    require dirname(__DIR__, 2).'/app/Services/Pharmacy/ReturnPersistence.php';
    $persistence = new \App\Services\Pharmacy\ReturnPersistence;
    $inventory = new \App\Services\Pharmacy\InventoryMutation;
    foreach ([null, 'insert', 'charge-update', 'inventory-save', 'summary', 'charge-restored', 'receipt-lost', 'commit', 'wrong-connection'] as $failure) {
        $db = new \ReturnTest\Connection; $db->failure = $failure;
        \Illuminate\Support\Facades\DB::$db = $db;
        $db->rows = [
            'hrxo' => [['docointkey' => 'ORDER', 'qtyissued' => 1, 'pchrgup' => 101.29, 'pcchrgamt' => 101.29]],
            'hrxoreturn' => [], 'pharm_drug_stocks' => [['id' => 1, 'stock_bal' => 10]],
            'pharm_drug_stock_issues' => [['id' => 1, 'qty' => 1, 'returned_qty' => 0]],
            'pharm_drug_stock_logs' => [['id' => 1, 'loc_code' => 3, 'dmdcomb' => 'MED', 'dmdctr' => 1, 'chrgcode' => 'FUND', 'return_qty' => 0]],
        ];
        $before = $db->rows; $success = false;
        try {
            $receipt = $inventory->runForOrders(['ORDER'], function () use ($db, $failure, $persistence, $inventory) {
                $db->callbacks++;
                $order = new \ReturnTest\Record($failure === 'wrong-connection' ? new \ReturnTest\Connection : $db, 'hrxo', $db->rows['hrxo'][0]);
                $receipt = $persistence->record($order, [
                    'docointkey' => 'ORDER', 'enccode' => 'ENCOUNTER', 'hpercode' => 'PATIENT',
                    'pcchrgcod' => 'SLIP', 'qty' => 1, 'returnby' => 'EMP', 'entryby' => 'EMP', 'returndate' => new \DateTimeImmutable('2026-12-15'),
                ]);
                $stock = new \ReturnTest\Record($db, 'pharm_drug_stocks', ['id' => 1, 'stock_bal' => 11]);
                $issue = new \ReturnTest\Record($db, 'pharm_drug_stock_issues', ['id' => 1, 'qty' => 0, 'returned_qty' => 1]);
                $persistence->saveInventory($stock); $persistence->saveInventory($issue);
                $inventory->incrementRecord(\ReturnTest\Logs::class, ['loc_code' => 3, 'dmdcomb' => 'MED', 'dmdctr' => 1, 'chrgcode' => 'FUND'], ['return_qty' => 1]);
                return $receipt;
            }, null, function ($receipt) use ($persistence, $db) {
                \ReturnTest\check($db->rows['pharm_drug_stock_logs'][0]['return_qty'] === 1, 'Verification ran before summary flushing');
                $persistence->verify($receipt); $db->verified = true;
            });
            $success = true; // Mirrors the component success notification after commit.
        } catch (\Throwable $error) {
            if ($failure === null) throw $error;
        }
        \ReturnTest\check($db->callbacks === 1 && $db->depth === 0, 'Callback replay or transaction leak');
        if ($failure === null) {
            \ReturnTest\check($success && $db->verified && count($db->rows['hrxoreturn']) === 1, 'Complete return did not commit');
            \ReturnTest\check($db->rows['hrxo'][0]['pcchrgamt'] === 0.0 && $db->rows['hrxo'][0]['qtyissued'] === 0.0 && $db->rows['pharm_drug_stocks'][0]['stock_bal'] === 11, 'Patient and stock did not commit together');
        } else {
            \ReturnTest\check(!$success && $db->rows === $before, 'Partial return persisted for failure: '.$failure);
        }
    }
    try { $persistence->verify(['fields' => []]); throw new \RuntimeException('Outside-transaction verification allowed'); }
    catch (\LogicException $expected) {}
    echo "PASS: atomic patient/inventory returns; insert, charge, stock, summary, verification and commit failures roll back; connection isolation; no premature success (in-memory only).\n";
}
