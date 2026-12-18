<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bow_tbl_household_assistance_items', function (Blueprint $table) {
            $table->index(['recipient_id', 'visit_id'], 'idx_assistance_items_recipient_visit');
        });
    }

    public function down(): void
    {
        Schema::table('bow_tbl_household_assistance_items', function (Blueprint $table) {
            $table->dropIndex('idx_assistance_items_recipient_visit');
        });
    }
};
