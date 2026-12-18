<?php

namespace App\Support;

use App\Models\BowRecipient;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class HouseholdWork
{
    public const TABLE = 'bow_tbl_household_work_events';
    public const CREATED = 'household_created';
    public const TAGGED = 'location_tagged';
    public const CORRECTED = 'pin_corrected';

    public static function record(int $householdId, User $actor, BowRecipient $head, string $action): void
    {
        DB::table(self::TABLE)->insert([
            'household_id' => $householdId,
            'user_id' => $actor->getKey(),
            'actor_name' => $actor->name ?: ($actor->username ?: 'Account #' . $actor->getKey()),
            'actor_role' => $actor->role ?: 'staff',
            'action' => $action,
            'household_head_name' => trim(implode(' ', array_filter([
                $head->first_name, $head->middle_name, $head->last_name, $head->extension,
            ]))),
            'barangay_id' => $head->barangay > 0 ? $head->barangay : null,
            'occurred_at' => now('UTC'),
        ]);
    }
}
