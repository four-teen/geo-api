<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bow_tbl_household_work_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('household_id');
            $table->unsignedBigInteger('user_id');
            $table->string('actor_name');
            $table->string('actor_role', 50);
            $table->string('action', 32);
            $table->string('household_head_name', 510);
            $table->unsignedInteger('barangay_id')->nullable();
            $table->dateTime('occurred_at');
            $table->index(['household_id', 'action', 'id'], 'idx_household_work_household');
            $table->index(['user_id', 'occurred_at', 'id'], 'idx_household_work_staff');
            $table->index(['occurred_at', 'user_id'], 'idx_household_work_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bow_tbl_household_work_events');
    }
};
