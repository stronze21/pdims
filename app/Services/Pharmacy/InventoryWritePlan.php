<?php

namespace App\Services\Pharmacy;

/** Request-local data only. No connections, model writes or external effects. */
class InventoryWritePlan
{
    public $groups = [], $stocks = [], $records = [], $plannedStocks = false;
    public static function compareIds($left, $right)
    {
        $left = ltrim((string) $left, '0') ?: '0';
        $right = ltrim((string) $right, '0') ?: '0';
        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }
    public static function sortedIds(array $ids)
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));
        foreach ($ids as $id) if (!preg_match('/^[0-9]+$/D', $id)) throw new \InvalidArgumentException('Invalid inventory row ID.');
        usort($ids, [self::class, 'compareIds']);
        return $ids;
    }
    public function selectStocks($key, $rows, $quantity)
    {
        if (!is_numeric($quantity) || !is_finite((float) $quantity) || $quantity <= 0) throw new \InvalidArgumentException('Invalid issue quantity.');
        $candidates = [];
        foreach ($rows as $row) $candidates[] = $row;
        usort($candidates, function ($a, $b) {
            return strcmp((string) $a->exp_date, (string) $b->exp_date) ?: self::compareIds($a->id, $b->id);
        });
        $ids = []; $remaining = (float) $quantity;
        foreach ($candidates as $row) {
            if ($remaining <= 0) break;
            if ((float) $row->stock_bal <= 0) continue;
            $ids[] = (string) $row->id;
            $this->stocks[(string) $row->id] = true;
            $remaining -= min($remaining, (float) $row->stock_bal);
        }
        if ($remaining > 0) throw new \InvalidArgumentException('Insufficient available stock.');
        $this->groups[$key] = ['ids' => $ids, 'quantity' => (float) $quantity];
    }
    public function addRecord($class, array $identity, array $deltas)
    {
        ksort($identity);
        $key = $class . ':' . serialize($identity);
        if (!isset($this->records[$key])) $this->records[$key] = ['class' => $class, 'identity' => $identity, 'deltas' => []];
        foreach ($deltas as $column => $value) {
            $value = $value ?? 0;
            if ((!is_numeric($value) && !is_bool($value)) || !is_finite((float) $value)) throw new \InvalidArgumentException('Invalid inventory delta.');
            $this->records[$key]['deltas'][$column] = ($this->records[$key]['deltas'][$column] ?? 0) + $value;
        }
    }
    public static function allocateReturns($issues, $quantity)
    {
        if (!is_numeric($quantity) || !is_finite((float) $quantity) || $quantity <= 0) throw new \InvalidArgumentException('Invalid return quantity.');
        $remaining = (float) $quantity; $result = [];
        foreach ($issues as $issue) {
            if ($remaining <= 0) break;
            $take = min($remaining, max(0, (float) $issue->qty));
            if ($take <= 0) continue;
            $result[] = ['issue' => $issue, 'quantity' => $take];
            $remaining -= $take;
        }
        if ($remaining > 0) {
            $available = (float) $quantity - $remaining;
            throw new \InvalidArgumentException(
                'Cannot return ' . $quantity . ': batch records contain only ' . $available .
                ' returnable units. Refresh the order; if this persists, ask pharmacy support to reconcile its issue and return history. Nothing was returned.'
            );
        }
        return $result;
    }
}
