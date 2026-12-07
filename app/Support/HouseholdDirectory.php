<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class HouseholdDirectory
{
    public static function query(?array $barangayIds): Builder
    {
        $query = DB::table('bow_tbl_households as households')
            ->join('bow_tbl_recipients as heads', 'heads.recipient_id', '=', 'households.household_head_recipient_id');

        if ($barangayIds !== null) {
            $query->whereIntegerInRaw('heads.barangay', $barangayIds);
        }

        return $query;
    }
}
