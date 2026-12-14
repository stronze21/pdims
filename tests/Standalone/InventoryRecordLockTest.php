<?php

// Pure PHP doubles only: no autoloader, Laravel bootstrap, PDO or real database.
namespace Illuminate\Support\Facades {
    final class DB {
        public static $current;
        public static function connection($name) {
            \RowTest\check($name === 'hospital', 'Unexpected connection');
            return self::$current;
        }
    }
}
namespace Illuminate\Validation {
    final class ValidationException extends \RuntimeException {
        public static function withMessages($messages) { return new self(json_encode($messages)); }
    }
}
namespace Illuminate\Database { class QueryException extends \RuntimeException { public $errorInfo = []; } }
namespace RowTest {
    function check($ok, $message) { if (!$ok) throw new \RuntimeException($message); }
    function connection($db, $callback) {
        $old = \Illuminate\Support\Facades\DB::$current;
        \Illuminate\Support\Facades\DB::$current = $db;
        try { return $callback(); } finally { \Illuminate\Support\Facades\DB::$current = $old; }
    }
    function rejects($callback, $class = \Illuminate\Validation\ValidationException::class) {
        try { $callback(); } catch (\Throwable $error) { check($error instanceof $class, 'Unexpected exception: ' . $error->getMessage()); return; }
        throw new \RuntimeException('Expected conflict/failure');
    }
    final class Server {
        public $locks = [], $rows = [], $next = 100, $lookupHook = null;
    }
    final class Connection {
        public $depth = 0, $requests = [], $undo = [], $queries = [];
        public function __construct(public $server, public $owner) {}
        public function getDriverName() { return 'sqlsrv'; }
        public function transactionLevel() { return $this->depth; }
        public function transaction($callback) {
            check(!$this->depth, 'Unexpected nested transaction');
            $this->depth = 1; $this->undo = [];
            try { return $callback(); }
            catch (\Throwable $e) {
                foreach ($this->undo as [$table, $id, $before]) {
                    if ($before === null) unset($this->server->rows[$table][$id]);
                    else $this->server->rows[$table][$id] = $before;
                }
                throw $e;
            } finally {
                foreach ($this->server->locks as &$owners) unset($owners[$this->owner]);
                unset($owners); $this->depth = 0;
            }
        }
        public function lock($key, $mode = 'Exclusive') {
            foreach ($this->server->locks[$key] ?? [] as $owner => $held) {
                if ($owner !== $this->owner && ($held === 'Exclusive' || $mode === 'Exclusive')) return false;
            }
            $this->server->locks[$key][$this->owner] = $mode;
            return true;
        }
        public function selectOne($sql, $bindings) {
            check(str_contains($sql, 'sp_getapplock') && $this->depth === 1, 'Unexpected app-lock query');
            [$key, $mode] = $bindings;
            $this->requests[] = $key;
            check(!str_starts_with($key, 'pdims-pharmacy-medicine:'), 'Medicine-wide lock acquired');
            return (object) ['result' => $this->lock($key, $mode) ? 0 : -1];
        }
        public function remember($table, $id) {
            $key = $table . ':' . $id;
            if (!array_key_exists($key, $this->undo)) $this->undo[$key] = [$table, $id, $this->server->rows[$table][$id] ?? null];
        }
        public function update($sql, $bindings) {
            check(str_contains($sql, 'WHERE id = ? AND stock_bal >= ?'), 'Deduction must use stock ID and balance condition');
            [$qty, $id, $minimum] = $bindings;
            check($this->depth === 1, 'Deduction outside transaction');
            if (!$this->lock('row:pharm_drug_stocks:' . $id)) throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Stock row busy']);
            $row = $this->server->rows['pharm_drug_stocks'][$id] ?? null;
            if (!$row || $row['stock_bal'] < $minimum) return 0;
            $this->remember('pharm_drug_stocks', $id);
            $this->server->rows['pharm_drug_stocks'][$id]['stock_bal'] -= $qty;
            return 1;
        }
    }
    #[\AllowDynamicProperties]
    final class Record {
        public function __construct(public $table, array $attributes, public $exists) { foreach ($attributes as $key => $value) $this->$key = $value; }
        public function getTable() { return 'hospital.dbo.' . $this->table; }
        public function getKey() { return $this->id; }
        public function newQuery() { return new Query($this->table); }
        public function save() {
            $db = \Illuminate\Support\Facades\DB::$current;
            if (!$this->exists) $this->id = $db->server->next++;
            if (!$db->lock('row:' . $this->table . ':' . $this->id)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['record' => 'Row busy']);
            }
            $db->remember($this->table, $this->id);
            $attributes = get_object_vars($this);
            unset($attributes['table'], $attributes['exists']);
            $db->server->rows[$this->table][$this->id] = $attributes;
            $this->exists = true;
        }
    }
    final class Query {
        private $id, $locked = false;
        public function __construct(private $table) {}
        public function firstOrNew($identity) {
            $db = \Illuminate\Support\Facades\DB::$current;
            $found = null;
            foreach ($db->server->rows[$this->table] ?? [] as $row) {
                $match = true;
                foreach ($identity as $key => $value) if (!array_key_exists($key, $row) || $row[$key] != $value) $match = false;
                if ($match) { $found = new Record($this->table, $row, true); break; }
            }
            $result = $found ?: new Record($this->table, $identity, false);
            if ($db->server->lookupHook) {
                $hook = $db->server->lookupHook; $db->server->lookupHook = null; $hook();
            }
            return $result;
        }
        public function whereKey($id) { $this->id = $id; return $this; }
        public function lockForUpdate() { $this->locked = true; return $this; }
        public function first() {
            $db = \Illuminate\Support\Facades\DB::$current;
            check($this->locked && $this->id !== null && $db->depth === 1, 'Existing record must be locked by its ID');
            $db->queries[] = [$this->table, $this->id];
            if (!$db->lock('row:' . $this->table . ':' . $this->id)) throw \Illuminate\Validation\ValidationException::withMessages(['record' => 'Row busy']);
            $row = $db->server->rows[$this->table][$this->id] ?? null;
            return $row ? new Record($this->table, $row, true) : null;
        }
    }
    final class Logs { public static function on($name) { check($name === 'hospital', 'Wrong summary connection'); return new Query('pharm_drug_stock_logs'); } }
    final class Cards { public static function on($name) { return new Query('pharm_drug_stock_cards'); } }
    final class Stocks { public static function on($name) { return new Query('pharm_drug_stocks'); } }
    final class Availability {
        private $filters = [];
        public function where($column, $operator, $value = null) {
            if ($value === null) { $value = $operator; $operator = '='; }
            $this->filters[] = [$column, $operator, $value]; return $this;
        }
        public function sum($column) {
            check($column === 'stock_bal', 'Unexpected availability aggregate');
            $sum = 0;
            foreach (\Illuminate\Support\Facades\DB::$current->server->rows['pharm_drug_stocks'] as $row) {
                $match = true;
                foreach ($this->filters as [$key, $operator, $value]) {
                    if ($operator === '=' ? $row[$key] != $value : $row[$key] <= $value) $match = false;
                }
                if ($match) $sum += $row[$column];
            }
            return $sum;
        }
    }
}
namespace App\Models\Pharmacy\Drugs {
    final class DrugStock { public static function where(...$args) { return (new \RowTest\Availability)->where(...$args); } }
}
namespace {
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/InventoryMutation.php';
    $inventory = new \App\Services\Pharmacy\InventoryMutation;
    $server = new \RowTest\Server;
    $a = new \RowTest\Connection($server, 'A'); $b = new \RowTest\Connection($server, 'B');
    $identity = ['loc_code' => '1', 'dmdcomb' => 'MED', 'dmdctr' => 1, 'chrgcode' => 'FUND', 'unit_price' => 10];
    $otherPrice = array_merge($identity, ['unit_price' => 20]);
    $server->rows['pharm_drug_stock_logs'] = [
        1 => array_merge($identity, ['id' => 1, 'issue_qty' => 10]),
        2 => array_merge($otherPrice, ['id' => 2, 'issue_qty' => 20]),
    ];
    foreach ([1, 2] as $id) $server->rows['pharm_drug_stocks'][$id] = [
        'id' => $id, 'dmdcomb' => 'MED', 'dmdctr' => 1, 'chrgcode' => 'FUND', 'loc_code' => '1', 'exp_date' => '2099-01-01', 'stock_bal' => 10,
    ];
    \RowTest\connection($a, function () use ($inventory, $b, $identity, $otherPrice) {
        $inventory->runForOrders(['a'], function () use ($inventory, $b, $identity, $otherPrice) {
            $row = $inventory->lockedRecord(\RowTest\Logs::class, $identity);
            $row->issue_qty += 2; $row->save();
            $inventory->deductStock(1, 2);
            \RowTest\connection($b, function () use ($inventory, $identity, $otherPrice) {
                $inventory->runForOrders(['b'], function () use ($inventory, $otherPrice) {
                    $other = $inventory->lockedRecord(\RowTest\Logs::class, $otherPrice);
                    $other->issue_qty++; $other->save();
                    $inventory->deductStock(2, 1);
                });
                \RowTest\rejects(function () use ($inventory, $identity) {
                    $inventory->runForOrders(['c'], function () use ($inventory, $identity) { $inventory->lockedRecord(\RowTest\Logs::class, $identity); });
                });
                \RowTest\rejects(function () use ($inventory) {
                    $inventory->runForOrders(['d'], function () use ($inventory) { $inventory->deductStock(1, 1); });
                });
            });
        });
    });
    \RowTest\check($server->rows['pharm_drug_stocks'][1]['stock_bal'] === 8 && $server->rows['pharm_drug_stocks'][2]['stock_bal'] === 9, 'Independent stock-ID balances changed');
    \RowTest\check($server->rows['pharm_drug_stock_logs'][1]['issue_qty'] === 12 && $server->rows['pharm_drug_stock_logs'][2]['issue_qty'] === 21, 'Independent summary updates lost');
    // A refresh under the native ID lock must discard the initial stale read.
    $server->lookupHook = function () use ($server) { $server->rows['pharm_drug_stock_logs'][1]['issue_qty'] = 30; };
    \RowTest\connection($a, function () use ($inventory, $identity) {
        $inventory->runForOrders(['refresh'], function () use ($inventory, $identity) {
            $row = $inventory->lockedRecord(\RowTest\Logs::class, $identity);
            \RowTest\check($row->issue_qty === 30, 'Stale value was returned after locking');
        });
    });
    $new = array_merge($identity, ['loc_code' => 'NEW']);
    \RowTest\connection($a, function () use ($inventory, $b, $new) {
        $inventory->runForOrders(['new-a'], function () use ($inventory, $b, $new) {
            $row = $inventory->lockedRecord(\RowTest\Logs::class, $new);
            \RowTest\check(!$row->exists, 'Unexpected new summary');
            \RowTest\connection($b, function () use ($inventory, $new) {
                \RowTest\rejects(function () use ($inventory, $new) {
                    $inventory->runForOrders(['new-b'], function () use ($inventory, $new) { $inventory->lockedRecord(\RowTest\Logs::class, $new); });
                });
                $differentFund = array_merge($new, ['chrgcode' => 'OTHER']);
                $inventory->runForOrders(['new-other'], function () use ($inventory, $differentFund) {
                    $other = $inventory->lockedRecord(\RowTest\Logs::class, $differentFund);
                    $other->issue_qty = 1; $other->save();
                });
            });
            $row->issue_qty = 1; $row->save();
        });
    });
    // Native row IDs are scoped to their own tables, not just medicine/ID.
    $server->rows['pharm_drug_stock_cards'][1] = array_merge($identity, ['id' => 1, 'iss' => 0]);
    \RowTest\connection($a, function () use ($inventory, $b, $identity) {
        $inventory->runForOrders(['table-a'], function () use ($inventory, $b, $identity) {
            $inventory->lockedRecord(\RowTest\Logs::class, $identity);
            \RowTest\connection($b, function () use ($inventory, $identity) {
                $inventory->runForOrders(['table-b'], function () use ($inventory, $identity) {
                    $card = $inventory->lockedRecord(\RowTest\Cards::class, $identity);
                    $card->iss++; $card->save();
                });
            });
        });
    });
    // A return's read/modify/save stock lock must conflict with an issue of that
    // exact stock ID, while a different batch of the same medicine can proceed.
    $stockIdentity = ['id' => 1, 'loc_code' => '1', 'dmdcomb' => 'MED', 'dmdctr' => 1, 'chrgcode' => 'FUND'];
    \RowTest\connection($a, function () use ($inventory, $b, $stockIdentity) {
        $inventory->runForOrders(['return'], function () use ($inventory, $b, $stockIdentity) {
            $stock = $inventory->lockedRecord(\RowTest\Stocks::class, $stockIdentity);
            $stock->stock_bal++; $stock->save();
            \RowTest\connection($b, function () use ($inventory) {
                \RowTest\rejects(function () use ($inventory) {
                    $inventory->runForOrders(['issue-conflict'], function () use ($inventory) { $inventory->deductStock(1, 1); });
                });
                $inventory->runForOrders(['issue-other-batch'], function () use ($inventory) { $inventory->deductStock(2, 1); });
            });
        });
    });
    // Recheck a missing identity after taking the creation gate: a competing
    // transaction may have committed that record after the initial lookup.
    $late = array_merge($identity, ['loc_code' => 'LATE']);
    $server->lookupHook = function () use ($server, $late) {
        $server->rows['pharm_drug_stock_logs'][50] = array_merge($late, ['id' => 50, 'issue_qty' => 5]);
    };
    \RowTest\connection($a, function () use ($inventory, $late) {
        $inventory->runForOrders(['late'], function () use ($inventory, $late) {
            $row = $inventory->lockedRecord(\RowTest\Logs::class, $late, true);
            \RowTest\check($row->exists && $row->id === 50, 'Creation gate did not recheck the missing row');
        });
    });
    // Failure must release row/creation locks and undo changes.
    \RowTest\connection($a, function () use ($inventory, $identity) {
        \RowTest\rejects(function () use ($inventory, $identity) {
            $inventory->runForOrders(['failure'], function () use ($inventory, $identity) {
                $row = $inventory->lockedRecord(\RowTest\Logs::class, $identity); $row->issue_qty = 999; $row->save();
                $inventory->deductStock(1, 100);
            });
        });
        \RowTest\rejects(function () use ($inventory, $identity) { $inventory->lockedRecord(\RowTest\Logs::class, $identity); }, \LogicException::class);
    });
    \RowTest\check($server->rows['pharm_drug_stock_logs'][1]['issue_qty'] === 30, 'Rollback lost summary value');
    \RowTest\connection($a, function () use ($inventory) {
        $inventory->runForOrders(['availability'], function () use ($inventory) {
            $order = (object) ['dmdcomb' => 'MED', 'dmdctr' => 1, 'orderfrom' => 'FUND', 'pchrgqty' => 8];
            $inventory->reserveStock([$order], '1');
            \RowTest\rejects(function () use ($inventory, $order) { $inventory->reserveStock([$order, $order, $order], '1'); });
            \RowTest\rejects(function () use ($inventory, $order) { $inventory->reserveStock([$order], '2'); });
        });
    });
    foreach ($server->locks as $owners) \RowTest\check(!$owners, 'Transaction left locks behind');
    echo "PASS: stock-ID deductions, independent same-medicine summaries, ID-lock refresh, missing-row creation, rollback and scoped availability (PHP doubles only).\n";
}
