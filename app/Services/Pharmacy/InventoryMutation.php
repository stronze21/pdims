<?php

namespace App\Services\Pharmacy;

use Illuminate\Support\Facades\DB;

/** Coordinates inventory writers in both applications, including legacy batch/log updates. */
class InventoryMutation
{
    /** Billing changes only: ownership replaces the global inventory gate. */
    public function runCharging(array $keys, $patient, callable $operation, ?callable $progress = null)
    {
        $keys = array_values(array_unique(array_map(function ($key) { return trim((string) $key, "'\""); }, $keys)));
        $patients = DB::connection('hospital')->table('hospital.dbo.hrxo')->whereIn('docointkey', $keys)->pluck('hpercode')->all();
        if (!$keys || count($patients) !== count($keys) || count(array_filter($patients, function ($value) use ($patient) { return trim((string) $value) !== trim((string) $patient); }))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'Selected orders do not match this patient. Refresh the orders.']);
        }
        return app(DispensingClaim::class)->forPatients([$patient], function () use ($operation, $progress) {
            return DB::connection('hospital')->transaction(function () use ($operation, $progress) {
                if ($progress) $progress('acquired');
                $result = $operation();
                if ($progress) $progress('committing');
                return $result;
            });
        });
    }

    /** Order locks prevent a second request from replaying a completed issuance. */
    public function runForOrders(array $keys, callable $operation, ?callable $progress = null)
    {
        // Retry only a deadlock while acquiring locks, before application work starts.
        // Never replay callbacks: they may change component state or register effects.
        for ($attempt = 1; ; $attempt++) {
            $started = false;
            try {
                return $this->runLockedOrders($keys, function () use ($operation, &$started) {
                    $started = true;
                    return $operation();
                }, $progress);
            } catch (\Throwable $error) {
                $deadlock = (int) $error->getCode() === 1205
                    || ($error instanceof \Illuminate\Database\QueryException && (int) ($error->errorInfo[1] ?? 0) === 1205);
                if ($started || !$deadlock || $attempt >= 3) throw $error;
                usleep(25000 * $attempt);
            }
        }
    }

    private function runLockedOrders(array $keys, callable $operation, ?callable $progress)
    {
        return DB::connection('hospital')->transaction(function () use ($keys, $operation, $progress) {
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
            $result = $operation();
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
        // Summary/card keys always include the medicine, but legacy rows may have
        // a missing location. Serialize the same medicine across locations until
        // those records have been reconciled; different medicines remain concurrent.
        $resources = [];
        foreach ($orders as $order) $resources[] = $this->resource('medicine', [$order->dmdcomb, $order->dmdctr]);
        $this->lockResources($resources);
        $required = [];
        foreach ($orders as $order) {
            if (!empty($order->ris)) continue;
            $key = $order->dmdcomb . ':' . $order->dmdctr . ':' . $order->orderfrom;
            if (!isset($required[$key])) $required[$key] = ['order' => $order, 'qty' => 0];
            $required[$key]['qty'] += (float) $order->pchrgqty;
        }
        ksort($required);
        foreach ($required as $entry) {
            $order = $entry['order'];
            $stocks = \App\Models\Pharmacy\Drugs\DrugStock::where('dmdcomb', $order->dmdcomb)
                ->where('dmdctr', $order->dmdctr)->where('chrgcode', $order->orderfrom)
                ->where('loc_code', $locationId)->where('exp_date', '>', date('Y-m-d'))
                ->where('stock_bal', '>', 0)->orderBy('id')->lockForUpdate()->get();
            if ($entry['qty'] <= 0 || (float) $stocks->sum('stock_bal') < $entry['qty']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Insufficient available stock. Refresh and select the items again.']);
            }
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
            $result = $operation();
            if ($progress) $progress('committing');
            return $result;
        });
    }
}
