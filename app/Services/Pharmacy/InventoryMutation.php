<?php

namespace App\Services\Pharmacy;

use Illuminate\Support\Facades\DB;

/** Coordinates inventory writers in both applications, including legacy batch/log updates. */
class InventoryMutation
{
    private static $writePlans = [];

    private function currentPlan()
    {
        return self::$writePlans[spl_object_hash(DB::connection('hospital'))] ?? null;
    }

    private function withWritePlan(callable $operation)
    {
        $key = spl_object_hash(DB::connection('hospital'));
        if (isset(self::$writePlans[$key])) return $operation();
        $plan = new InventoryWritePlan();
        self::$writePlans[$key] = $plan;
        try {
            $result = $operation();
            $this->flushRecords($plan);
            return $result;
        } finally {
            // Rollback and long-lived workers must never retain a previous plan.
            unset(self::$writePlans[$key]);
        }
    }

    private function stockGroup($order, $location)
    {
        return serialize([(string) $order->dmdcomb, (string) $order->dmdctr, (string) $order->orderfrom, (string) $location]);
    }

    private function creationResource($record, array $identity)
    {
        $table = strtolower(substr(strrchr('.' . $record->getTable(), '.'), 1));
        if (!in_array($table, ['pharm_drug_stocks', 'pharm_drug_stock_logs', 'pharm_drug_stock_cards'], true)) throw new \InvalidArgumentException('Unsupported inventory record.');
        $key = [];
        foreach (['loc_code', 'dmdcomb', 'dmdctr', 'chrgcode'] as $column) {
            if (!array_key_exists($column, $identity)) throw new \InvalidArgumentException('Incomplete inventory identity.');
            $key[] = $identity[$column];
        }
        return $this->resource('create-' . $table, $key);
    }

    public function incrementRecord($class, array $identity, array $deltas)
    {
        $plan = $this->currentPlan();
        if (!$plan || DB::connection('hospital')->transactionLevel() < 1) throw new \LogicException('Inventory deltas require a managed transaction.');
        $plan->addRecord($class, $identity, $deltas);
    }

    private function deltaColumns($table)
    {
        return $table === 'pharm_drug_stock_cards'
            ? ['iss', 'rec', 'bal']
            : ['issue_qty', 'return_qty', 'wholesale', 'ems', 'maip', 'caf', 'ris', 'pay', 'service', 'konsulta', 'pcso', 'phic', 'opdpay', 'doh_free', 'gamot'];
    }

    private function flushRecords(InventoryWritePlan $plan)
    {
        if (!$plan->records) return;
        $pending = []; $creation = [];
        foreach ($plan->records as $entry) {
            $record = $entry['class']::on('hospital')->firstOrNew($entry['identity']);
            $table = strtolower(substr(strrchr('.' . $record->getTable(), '.'), 1));
            if (!in_array($table, ['pharm_drug_stock_logs', 'pharm_drug_stock_cards'], true)) throw new \InvalidArgumentException('Unsupported inventory delta table.');
            foreach (array_keys($entry['deltas']) as $column) {
                if (!in_array($column, $this->deltaColumns($table), true)) throw new \InvalidArgumentException('Unsupported inventory delta column.');
            }
            if (!$record->exists) $creation[] = $this->creationResource($record, $entry['identity']);
            $pending[] = $entry + ['table' => $table, 'record' => $record];
        }
        $this->lockResources($creation);
        // Recheck after creation gates: another transaction may have inserted a row.
        $existing = [];
        foreach ($pending as &$entry) {
            $entry['record'] = $entry['class']::on('hospital')->firstOrNew($entry['identity']);
            if ($entry['record']->exists) $existing[$entry['table']][(string) $entry['record']->getKey()] = $entry['record'];
        }
        unset($entry);
        // Stock locks were acquired before application writes. Now acquire every
        // existing log ID, then every card ID, before changing either table.
        foreach (['pharm_drug_stock_logs', 'pharm_drug_stock_cards'] as $table) {
            foreach (InventoryWritePlan::sortedIds(array_keys($existing[$table] ?? [])) as $id) {
                $row = $existing[$table][$id]->newQuery()->whereKey($id)->lockForUpdate()->first();
                if (!$row) throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'Inventory changed. Refresh before continuing.']);
                $existing[$table][$id] = $row;
            }
        }
        usort($pending, function ($a, $b) {
            $rank = ['pharm_drug_stock_logs' => 0, 'pharm_drug_stock_cards' => 1];
            return ($rank[$a['table']] <=> $rank[$b['table']]) ?: strcmp(serialize($a['identity']), serialize($b['identity']));
        });
        $updates = [];
        foreach ($pending as $entry) {
            $record = $entry['record'];
            if (!$record->exists) {
                $record = $entry['class']::on('hospital')->firstOrNew($entry['identity']);
                if (!$record->exists) {
                    // Preserve one INSERT with meaningful initial totals, as in
                    // the original Eloquent save, instead of inserting zeros
                    // and firing a second update for a new record.
                    foreach ($entry['deltas'] as $column => $amount) $record->$column = $amount;
                    if ($record->save() === false) throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'Inventory totals could not be saved. Nothing was changed.']);
                    continue;
                }
            }
            $key = $entry['table'] . ':' . $record->getKey();
            if (!isset($updates[$key])) $updates[$key] = ['table' => $entry['table'], 'record' => $record, 'deltas' => []];
            foreach ($entry['deltas'] as $column => $amount) $updates[$key]['deltas'][$column] = ($updates[$key]['deltas'][$column] ?? 0) + $amount;
        }
        uasort($updates, function ($a, $b) {
            $rank = ['pharm_drug_stock_logs' => 0, 'pharm_drug_stock_cards' => 1];
            return ($rank[$a['table']] <=> $rank[$b['table']]) ?: InventoryWritePlan::compareIds($a['record']->getKey(), $b['record']->getKey());
        });
        foreach ($updates as $update) {
            $allowed = $this->deltaColumns($update['table']);
            $sets = []; $bindings = [];
            foreach ($update['deltas'] as $column => $amount) {
                if (!in_array($column, $allowed, true)) throw new \InvalidArgumentException('Unsupported inventory delta column.');
                $sets[] = '[' . $column . '] = COALESCE([' . $column . '], 0) + ?';
                $bindings[] = $amount;
            }
            $record = $update['record'];
            if ($record->usesTimestamps() && $record->getUpdatedAtColumn()) {
                $sets[] = '[' . $record->getUpdatedAtColumn() . '] = ?';
                $bindings[] = $record->freshTimestampString();
            }
            $bindings[] = $record->getKey();
            $changed = DB::connection('hospital')->update('UPDATE hospital.dbo.' . $update['table'] . ' SET ' . implode(', ', $sets) . ' WHERE id = ?', $bindings);
            if ($changed !== 1) throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'Inventory changed. Refresh before continuing.']);
        }
    }

    public function stocksForIssue($order, $location)
    {
        $plan = $this->currentPlan(); $ids = [];
        if ($plan && $plan->plannedStocks && empty($order->ris) && !isset($plan->groups[$this->stockGroup($order, $location)])) {
            throw new \LogicException('Attempted to issue an unplanned stock group.');
        }
        if ($plan && empty($order->ris) && isset($plan->groups[$this->stockGroup($order, $location)])) {
            $ids = $plan->groups[$this->stockGroup($order, $location)]['ids'];
        }
        return $this->readStocksForIssue($order, $location, $ids);
    }

    private function readStocksForIssue($order, $location, array $ids = [], $preflight = false)
    {
        $filter = $ids ? ' AND pharm_drug_stocks.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : '';
        $columns = $preflight ? 'DISTINCT pharm_drug_stocks.id, pharm_drug_stocks.exp_date, pharm_drug_stocks.stock_bal' : 'pharm_drug_stocks.*, hdmhdrprice.dmduprice';
        return DB::connection('hospital')->select(
            'SELECT ' . $columns . ' FROM hospital.dbo.pharm_drug_stocks
             JOIN hospital.dbo.hdmhdrprice ON pharm_drug_stocks.dmdprdte = hdmhdrprice.dmdprdte
             WHERE pharm_drug_stocks.dmdcomb = ? AND pharm_drug_stocks.dmdctr = ?
               AND pharm_drug_stocks.chrgcode = ? AND pharm_drug_stocks.loc_code = ?
               AND pharm_drug_stocks.exp_date > ? AND pharm_drug_stocks.stock_bal > 0' . $filter . '
             ORDER BY pharm_drug_stocks.exp_date ASC, pharm_drug_stocks.id ASC',
            array_merge([$order->dmdcomb, $order->dmdctr, $order->orderfrom, $location, date('Y-m-d')], $ids)
        );
    }

    public function planReturns($issues, $quantity, $order, $location)
    {
        try { $returns = InventoryWritePlan::allocateReturns($issues, $quantity); }
        catch (\InvalidArgumentException $error) { throw \Illuminate\Validation\ValidationException::withMessages(['return_qty' => $error->getMessage()]); }
        $creation = [];
        foreach ($returns as &$entry) {
            $issue = $entry['issue']; $source = $issue->stock;
            $entry['identity'] = [
                'dmdcomb' => $order->dmdcomb, 'dmdctr' => $order->dmdctr, 'loc_code' => $location,
                'chrgcode' => $issue->chrgcode, 'exp_date' => $issue->exp_date, 'retail_price' => $order->pchrgup,
                'drug_concat' => $source->drug_concat, 'dmdnost' => $source->dmdnost, 'strecode' => $source->strecode,
                'formcode' => $source->formcode, 'rtecode' => $source->rtecode, 'brandname' => $source->brandname,
                'dmdrem' => $source->dmdrem, 'dmdrxot' => $source->dmdrxot, 'gencode' => $source->gencode,
                'dmdprdte' => $source->dmdprdte,
            ];
            $entry['stock'] = \App\Models\Pharmacy\Drugs\DrugStock::on('hospital')->firstOrNew($entry['identity']);
            if (!$entry['stock']->exists) $creation[] = $this->creationResource($entry['stock'], $entry['identity']);
        }
        unset($entry);
        $this->lockResources($creation);
        $existing = [];
        foreach ($returns as &$entry) {
            $entry['stock'] = \App\Models\Pharmacy\Drugs\DrugStock::on('hospital')->firstOrNew($entry['identity']);
            if ($entry['stock']->exists) $existing[(string) $entry['stock']->getKey()] = $entry['stock'];
        }
        unset($entry);
        foreach (InventoryWritePlan::sortedIds(array_keys($existing)) as $id) {
            $existing[$id] = $existing[$id]->newQuery()->whereKey($id)->lockForUpdate()->first();
            if (!$existing[$id]) throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Return stock changed. Refresh before continuing.']);
        }
        $resolved = [];
        foreach ($returns as &$entry) {
            if ($entry['stock']->exists) $entry['stock'] = $existing[(string) $entry['stock']->getKey()];
            else $entry['stock'] = $this->lockedRecord(\App\Models\Pharmacy\Drugs\DrugStock::class, $entry['identity'], true);
            $id = (string) $entry['stock']->getKey();
            if (isset($resolved[$id])) $entry['stock'] = $resolved[$id];
            else $resolved[$id] = $entry['stock'];
        }
        unset($entry);
        return $returns;
    }


    /** Billing changes only: ownership replaces the global inventory gate. */
    public function runCharging(array $keys, $patient, callable $operation, ?callable $progress = null)
    {
        $keys = array_values(array_unique(array_map(function ($key) { return trim((string) $key, "'\""); }, $keys)));
        $patients = DB::connection('hospital')->table('hospital.dbo.hrxo')->whereRaw(\App\Support\HospitalKey::orderPredicate($keys), $keys)->pluck('hpercode')->all();
        if (!$keys || count($patients) !== count($keys) || count(array_filter($patients, function ($value) use ($patient) { return trim((string) $value) !== trim((string) $patient); }))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'Selected orders do not match this patient. Refresh the orders.']);
        }
        return app(DispensingClaim::class)->forPatients([$patient], function () use ($operation, $progress) {
            return DB::connection('hospital')->transaction(function () use ($operation, $progress) {
                if ($progress) $progress('acquired');
                $result = $this->withWritePlan($operation);
                if ($progress) $progress('committing');
                return $result;
            });
        });
    }

    /** Order locks prevent a second request from replaying a completed issuance. */
    public function runForOrders(array $keys, callable $operation, ?callable $progress = null, ?callable $verify = null)
    {
        // Retry only a deadlock while acquiring locks, before application work starts.
        // Never replay callbacks: they may change component state or register effects.
        for ($attempt = 1; ; $attempt++) {
            $started = false;
            try {
                return $this->runLockedOrders($keys, function () use ($operation, &$started) {
                    $started = true;
                    return $operation();
                }, $progress, $verify);
            } catch (\Throwable $error) {
                $deadlock = (int) $error->getCode() === 1205
                    || ($error instanceof \Illuminate\Database\QueryException && (int) ($error->errorInfo[1] ?? 0) === 1205);
                if ($started || !$deadlock || $attempt >= 3) throw $error;
                usleep(25000 * $attempt);
            }
        }
    }

    /**
     * Protect the row being changed, rather than every batch of its medicine.
     * Existing rows are re-read under their primary-key update lock. A missing
     * row needs a creation gate before rechecking firstOrNew: row IDs do not
     * exist yet. Price/description variants share that gate only during creation
     * so overlapping legacy lookup shapes cannot race to insert a new record.
     */
    public function lockedRecord($modelClass, array $identity, $create = false)
    {
        if (DB::connection('hospital')->transactionLevel() < 1) {
            throw new \LogicException('Inventory records require a transaction.');
        }
        $record = $modelClass::on('hospital')->firstOrNew($identity);
        if (!$record->exists) {
            $table = strtolower(substr(strrchr('.' . $record->getTable(), '.'), 1));
            if (!in_array($table, ['pharm_drug_stocks', 'pharm_drug_stock_logs', 'pharm_drug_stock_cards'], true)) {
                throw new \InvalidArgumentException('Unsupported inventory record.');
            }
            $creationKey = [];
            foreach (['loc_code', 'dmdcomb', 'dmdctr', 'chrgcode'] as $column) {
                if (!array_key_exists($column, $identity)) {
                    throw new \InvalidArgumentException('Incomplete inventory record identity.');
                }
                $creationKey[] = $identity[$column];
            }
            $this->acquireLock($this->resource('create-' . $table, $creationKey), 'Exclusive');
            $record = $modelClass::on('hospital')->firstOrNew($identity);
        }
        if ($record->exists) {
            // Do not increment a value read before a concurrent transaction
            // finished. Resolve and lock the actual row by its own primary key.
            $record = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->first();
            if (!$record) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'transaction' => 'The inventory record changed. Refresh before continuing.',
                ]);
            }
        } elseif ($create) {
            $record->save();
        }
        return $record;
    }

    private function runLockedOrders(array $keys, callable $operation, ?callable $progress, ?callable $verify)
    {
        return DB::connection('hospital')->transaction(function () use ($keys, $operation, $progress, $verify) {
            if ($progress) $progress('waiting');
            // Shared with other issuers, exclusive against unconverted legacy writers.
            // Keep the original resource name for compatibility during deployment.
            $this->acquireLock('pdims-pharmacy-inventory', 'Shared');
            $resources = [];
            foreach ($keys as $key) {
                $resources[] = $this->resource('order', [trim((string) $key, "'\"")]);
            }
            $this->lockResources($resources);
            if ($progress) $progress('acquired');
            $result = $this->withWritePlan($operation);
            // Verify persisted patient state after all inventory deltas, before commit.
            if ($verify) $verify($result);
            if ($progress) $progress('committing');
            return $result;
        });
    }

    private function resource($kind, array $parts)
    {
        $parts = array_map(function ($part) { return strtoupper(rtrim((string) $part)); }, $parts);
        return 'pdims-pharmacy-' . $kind . ':' . hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    private function lockResources(array $resources)
    {
        $resources = array_values(array_unique($resources));
        sort($resources, SORT_STRING);
        foreach ($resources as $resource) $this->acquireLock($resource, 'Exclusive');
    }

    private function acquireLock($resource, $mode)
    {
        $db = DB::connection('hospital');
        if ($db->transactionLevel() < 1 || $db->getDriverName() !== 'sqlsrv') {
            throw new \LogicException('Targeted inventory locking requires a SQL Server transaction.');
        }
        $result = $db->selectOne(
            'DECLARE @result int; EXEC @result = sp_getapplock @Resource = ?, @LockMode = ?, @LockOwner = \'Transaction\', @LockTimeout = 15000; SELECT @result AS result;',
            [$resource, $mode]
        );
        if ($result && (int) $result->result === -3) {
            throw new \RuntimeException('Inventory lock acquisition was a deadlock victim.', 1205);
        }
        if (!$result || (int) $result->result < 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'transaction' => 'The selected inventory is being processed. Refresh the orders before trying again.',
            ]);
        }
    }

    /** Conditional arithmetic prevents overwriting a changed balance or overselling. */
    public function deductStock($stockId, $quantity)
    {
        $db = DB::connection('hospital');
        if ($db->transactionLevel() < 1) throw new \LogicException('Stock deductions require a transaction.');
        if (!is_numeric($quantity) || !is_finite((float) $quantity) || (float) $quantity <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Issue quantities must be positive.']);
        }
        $plan = $this->currentPlan();
        if ($plan && $plan->plannedStocks && !isset($plan->stocks[(string) $stockId])) {
            throw new \LogicException('Attempted to deduct an unplanned stock row.');
        }
        $changed = $db->update(
            'UPDATE hospital.dbo.pharm_drug_stocks SET stock_bal = stock_bal - ? WHERE id = ? AND stock_bal >= ?',
            [$quantity, $stockId, $quantity]
        );
        if ($changed !== 1) {
            throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Available stock changed. Nothing was issued; refresh the orders.']);
        }
        return $changed;
    }

    public function reserveStock($orders, $locationId)
    {
        $plan = $this->currentPlan();
        if (!$plan || DB::connection('hospital')->transactionLevel() < 1) throw new \LogicException('Stock planning requires a managed transaction.');
        if ($plan->stocks) throw new \LogicException('Stock locks must be planned once before writes.');
        $plan->plannedStocks = true;
        $required = [];
        foreach ($orders as $order) {
            if (!empty($order->ris)) continue;
            $key = $this->stockGroup($order, $locationId);
            if (!isset($required[$key])) $required[$key] = ['order' => $order, 'qty' => 0];
            $required[$key]['qty'] += (float) $order->pchrgqty;
        }
        foreach ($required as $key => $entry) {
            $order = $entry['order'];
            $rows = $this->readStocksForIssue($order, $locationId, [], true);
            try { $plan->selectStocks($key, $rows, $entry['qty']); }
            catch (\InvalidArgumentException $error) { throw \Illuminate\Validation\ValidationException::withMessages(['stock' => $error->getMessage()]); }
        }
        $locked = [];
        foreach (InventoryWritePlan::sortedIds(array_keys($plan->stocks)) as $id) {
            // Individual primary-key reads establish lock order independently of
            // the optimizer's scan/sort choices for a multi-row SELECT.
            $row = DB::connection('hospital')->table('hospital.dbo.pharm_drug_stocks')->where('id', $id)->lockForUpdate()->first();
            if (!$row) throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Stock changed. Refresh before continuing.']);
            $locked[$id] = $row;
        }
        foreach ($plan->groups as $group) {
            $available = 0;
            foreach ($group['ids'] as $id) $available += max(0, (float) $locked[$id]->stock_bal);
            if ($available < $group['quantity']) throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Available stock changed. Nothing was issued; refresh the orders.']);
        }
    }

    public function run(callable $operation, ?callable $progress = null)
    {
        $db = DB::connection('hospital');
        return $db->transaction(function () use ($db, $operation, $progress) {
            if ($progress) $progress('waiting');
            if ($db->getDriverName() === 'sqlsrv') {
                // The transaction owns the lock, so SQL Server releases it even on rollback.
                // Keep one shared resource until all legacy summary rows have natural unique keys.
                $result = $db->selectOne("DECLARE @result int; EXEC @result = sp_getapplock @Resource = 'pdims-pharmacy-inventory', @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 15000; SELECT @result AS result;");
                if (!$result || (int) $result->result < 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'Inventory is busy. Refresh and try again.']);
                }
            }
            if ($progress) $progress('acquired');
            $result = $this->withWritePlan($operation);
            if ($progress) $progress('committing');
            return $result;
        });
    }
}
