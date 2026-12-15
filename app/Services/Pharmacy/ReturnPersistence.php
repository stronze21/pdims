<?php

namespace App\Services\Pharmacy;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Patient and inventory return writes must share the managed hospital transaction. */
class ReturnPersistence
{
    private function connection()
    {
        $db = DB::connection('hospital');
        if ($db->transactionLevel() < 1) throw new \LogicException('Returns require a hospital transaction.');
        return $db;
    }

    private function failed()
    {
        throw ValidationException::withMessages(['return_qty' => 'The return could not be saved completely. Nothing was returned; refresh the order and try again.']);
    }

    public function record($order, array $fields)
    {
        $db = $this->connection();
        if ($order->getConnection() !== $db || $fields['docointkey'] !== $order->docointkey) {
            throw new \LogicException('Return order must use the managed hospital connection.');
        }
        $quantity = (float) $fields['qty'];
        if (!is_finite($quantity) || $quantity <= 0 || $quantity > (float) $order->qtyissued) $this->failed();
        $remaining = (float) $order->qtyissued - $quantity;
        $amount = round((float) $order->pchrgup * $remaining, 2);
        if (!$db->table('hospital.dbo.hrxoreturn')->insert($fields)) $this->failed();
        $changed = $db->table('hospital.dbo.hrxo')
            ->where('docointkey', $order->docointkey)
            ->where('qtyissued', $order->qtyissued)
            ->where('pcchrgamt', $order->pcchrgamt)
            ->update(['qtyissued' => $remaining, 'pcchrgamt' => $amount]);
        if ($changed !== 1) $this->failed();
        return ['fields' => $fields, 'qtyissued' => $remaining, 'pcchrgamt' => $amount];
    }

    public function saveInventory($record)
    {
        $db = $this->connection();
        if ($record->getConnection() !== $db) throw new \LogicException('Return inventory must use the managed hospital connection.');
        if ($record->save() !== true) $this->failed();
    }

    /** Run after summary/card flushing, while rollback is still possible. */
    public function verify($receipt)
    {
        if ($receipt === null) return; // Duplicate-return branch made no changes.
        $db = $this->connection();
        $fields = $receipt['fields'];
        $order = $db->table('hospital.dbo.hrxo')->where('docointkey', $fields['docointkey'])->first();
        if (!$order || (float) $order->qtyissued !== $receipt['qtyissued'] || (float) $order->pcchrgamt !== $receipt['pcchrgamt']) $this->failed();
        $returns = $db->table('hospital.dbo.hrxoreturn');
        foreach (['docointkey', 'enccode', 'hpercode', 'pcchrgcod', 'qty', 'returnby', 'entryby'] as $column) {
            $returns->where($column, $fields[$column]);
        }
        if ($returns->whereDate('returndate', $fields['returndate']->format('Y-m-d'))->count() !== 1) $this->failed();
    }
}
