<?php

// Pure PHP doubles only. No autoloader, Laravel bootstrap, PDO or database access.
namespace Illuminate\Support\Facades {
    class DB {
        public static $current;
        public static function connection($name) {
            if ($name !== 'hospital') throw new \RuntimeException('Unexpected connection');
            return self::$current;
        }
    }
}
namespace Illuminate\Validation {
    class ValidationException extends \RuntimeException {
        public static function withMessages($messages) { return new self(json_encode($messages)); }
    }
}
namespace Illuminate\Database {
    class QueryException extends \RuntimeException { public $errorInfo = []; }
}
namespace {
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/InventoryMutation.php';

    function checkInventory($condition, $message) {
        if (!$condition) throw new \RuntimeException($message);
    }
    function expectInventoryFailure(callable $operation, $class) {
        try { $operation(); } catch (\Throwable $error) {
            checkInventory($error instanceof $class, 'Unexpected failure: ' . get_class($error));
            return;
        }
        throw new \RuntimeException('Expected operation to fail');
    }
    class InventoryServerDouble {
        public $locks = [], $balances = [1 => 10, 2 => 10];
    }
    class InventoryConnectionDouble {
        public $server, $owner, $depth = 0, $requests = [], $results = [], $attempts = 0, $updates = 0;
        public function __construct($server, $owner) { $this->server = $server; $this->owner = $owner; }
        public function getDriverName() { return 'sqlsrv'; }
        public function transactionLevel() { return $this->depth; }
        public function transaction(callable $operation) {
            checkInventory($this->depth === 0, 'Fixture expects an outer transaction');
            $this->attempts++;
            $this->depth++;
            $balances = $this->server->balances;
            try { return $operation(); }
            catch (\Throwable $error) { $this->server->balances = $balances; throw $error; }
            finally {
                $this->depth--;
                foreach ($this->server->locks as $resource => &$owners) unset($owners[$this->owner]);
                unset($owners);
            }
        }
        public function selectOne($sql, $bindings = []) {
            checkInventory(strpos($sql, 'sp_getapplock') !== false, 'Only lock simulation is permitted');
            [$resource, $mode] = $bindings ?: ['pdims-pharmacy-inventory', 'Exclusive'];
            $this->requests[] = [$resource, $mode];
            if ($this->results) return (object) ['result' => array_shift($this->results)];
            foreach ($this->server->locks[$resource] ?? [] as $owner => $heldMode) {
                if ($owner !== $this->owner && ($mode === 'Exclusive' || $heldMode === 'Exclusive')) return (object) ['result' => -1];
            }
            $this->server->locks[$resource][$this->owner] = $mode;
            return (object) ['result' => 0];
        }
        public function update($sql, $bindings) {
            checkInventory(strpos($sql, 'SET stock_bal = stock_bal - ?') !== false
                && strpos($sql, 'AND stock_bal >= ?') !== false, 'Deduction must be conditional arithmetic');
            [$quantity, $id, $minimum] = $bindings;
            $this->updates++;
            if (!isset($this->server->balances[$id]) || $this->server->balances[$id] < $minimum) return 0;
            $this->server->balances[$id] -= $quantity;
            return 1;
        }
    }
    function inventoryConnection($db, callable $operation) {
        $previous = \Illuminate\Support\Facades\DB::$current;
        \Illuminate\Support\Facades\DB::$current = $db;
        try { return $operation(); } finally { \Illuminate\Support\Facades\DB::$current = $previous; }
    }
    // RIS fixtures exercise medicine locks without invoking an Eloquent model.
    function inventoryMedicine($code) { return [(object) ['dmdcomb' => $code, 'dmdctr' => 1, 'ris' => true]]; }

    $server = new InventoryServerDouble;
    $first = new InventoryConnectionDouble($server, 'first');
    $second = new InventoryConnectionDouble($server, 'second');
    $inventory = new \App\Services\Pharmacy\InventoryMutation;
    $validation = \Illuminate\Validation\ValidationException::class;

    inventoryConnection($first, function () use ($inventory, $second, $validation) {
        $inventory->runForOrders(['order-a'], function () use ($inventory, $second, $validation) {
            $inventory->reserveStock(inventoryMedicine('medicine-a'), 1);
            inventoryConnection($second, function () use ($inventory, $validation) {
                // Different orders/medicines must run while the first is still active.
                checkInventory($inventory->runForOrders(['order-b'], function () use ($inventory) {
                    $inventory->reserveStock(inventoryMedicine('medicine-b'), 1);
                    return 'concurrent';
                }) === 'concurrent', 'Independent issuance was blocked');
                $executed = false;
                expectInventoryFailure(function () use ($inventory, &$executed) {
                    $inventory->runForOrders(['ORDER-A'], function () use (&$executed) { $executed = true; });
                }, $validation);
                checkInventory(!$executed, 'Overlapping order entered its callback');
                expectInventoryFailure(function () use ($inventory) {
                    $inventory->runForOrders(['order-c'], function () use ($inventory) {
                        $inventory->reserveStock(inventoryMedicine('MEDICINE-A'), 99);
                    });
                }, $validation);
                expectInventoryFailure(function () use ($inventory) { $inventory->run(function () {}); }, $validation);
            });
        });
        // Locks must be released at commit.
        inventoryConnection($second, function () use ($inventory) { $inventory->runForOrders(['order-a'], function () {}); });
    });

    inventoryConnection($first, function () use ($inventory, $second, $validation) {
        $inventory->run(function () use ($inventory, $second, $validation) {
            inventoryConnection($second, function () use ($inventory, $validation) {
                expectInventoryFailure(function () use ($inventory) { $inventory->runForOrders(['order-z'], function () {}); }, $validation);
            });
        });
    });

    $retry = new InventoryConnectionDouble($server, 'retry');
    $retry->results = [-3];
    $executions = 0;
    inventoryConnection($retry, function () use ($inventory, &$executions) {
        $inventory->runForOrders(['retry'], function () use (&$executions) { $executions++; });
    });
    checkInventory($retry->attempts === 2 && $executions === 1, 'Pre-operation deadlock retry failed');

    $failure = new InventoryConnectionDouble($server, 'failure');
    $executions = 0;
    inventoryConnection($failure, function () use ($inventory, &$executions) {
        expectInventoryFailure(function () use ($inventory, &$executions) {
            $inventory->runForOrders(['failed'], function () use ($inventory, &$executions) {
                $executions++;
                $inventory->deductStock(1, 3);
                throw new \RuntimeException('Simulated deadlock after application work', 1205);
            });
        }, \RuntimeException::class);
    });
    checkInventory($failure->attempts === 1 && $executions === 1 && $server->balances[1] === 10,
        'Started callbacks must roll back without automatic replay');

    inventoryConnection($failure, function () use ($inventory, $validation) {
        expectInventoryFailure(function () use ($inventory) {
            $inventory->runForOrders(['insufficient'], function () use ($inventory) {
                $inventory->deductStock(1, 3);
                $inventory->deductStock(2, 11);
            });
        }, $validation);
        foreach ([0, -1, 'invalid', INF, NAN] as $quantity) {
            expectInventoryFailure(function () use ($inventory, $quantity) {
                $inventory->runForOrders(['invalid'], function () use ($inventory, $quantity) { $inventory->deductStock(1, $quantity); });
            }, $validation);
        }
        expectInventoryFailure(function () use ($inventory) { $inventory->deductStock(1, 1); }, \LogicException::class);
        $inventory->runForOrders(['valid'], function () use ($inventory) { $inventory->deductStock(1, 4); });
    });
    checkInventory($server->balances === [1 => 6, 2 => 10], 'Conditional deductions or batch rollback failed');

    $ordered = new InventoryConnectionDouble($server, 'ordered');
    inventoryConnection($ordered, function () use ($inventory) {
        $inventory->runForOrders(['z', 'a', 'z'], function () use ($inventory) {
            $inventory->reserveStock(array_merge(inventoryMedicine('z'), inventoryMedicine('a')), 1);
        });
    });
    $orderResources = array_column(array_slice($ordered->requests, 1, 2), 0);
    $medicineResources = array_column(array_slice($ordered->requests, 3), 0);
    $sortedOrders = $orderResources; sort($sortedOrders, SORT_STRING);
    $sortedMedicines = $medicineResources; sort($sortedMedicines, SORT_STRING);
    checkInventory(count($ordered->requests) === 5 && $orderResources === $sortedOrders && $medicineResources === $sortedMedicines,
        'Multi-order/medicine locks must be unique and consistently ordered');
    echo "PASS: independent issuers, overlapping orders/medicines, legacy exclusion, lock release, safe retry, rollback and conditional deductions (PHP doubles only).\n";
}
