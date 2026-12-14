<?php

namespace App\Services\Pharmacy;

/** Shared pending-order predicate; the location applies to every status branch. */
class PendingOrderScope
{
    public static function apply($query, $from, $until, $location = null)
    {
        $query->where('rxo.dodate', '>=', $from)->where('rxo.dodate', '<', $until)
            ->where(function ($status) {
                $status->whereIn('rxo.estatus', ['U', 'P'])
                    ->orWhere(function ($issued) {
                        $issued->where('rxo.estatus', 'S')->where(function ($slip) {
                            $slip->whereNull('rxo.pcchrgcod')->orWhere('rxo.pcchrgcod', '');
                        });
                    });
            });
        if ($location !== null) $query->where('rxo.loc_code', $location);
        return $query;
    }
}
