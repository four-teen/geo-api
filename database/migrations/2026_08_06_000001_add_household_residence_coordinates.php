<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('bow_tbl_households', 'latitude')) {
            Schema::table('bow_tbl_households', function (Blueprint $table) {
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->decimal('location_accuracy_meters', 10, 2)->nullable();
                $table->dateTime('location_captured_at')->nullable();
            });
        }

        if (!Schema::hasColumn('bow_tbl_recipients', 'legacy_location_retired_at')) {
            Schema::table('bow_tbl_recipients', function (Blueprint $table) {
                $table->dateTime('legacy_location_retired_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('bow_tbl_recipients', function (Blueprint $table) {
            $table->dropColumn('legacy_location_retired_at');
        });
        Schema::table('bow_tbl_households', function (Blueprint $table) {
            $table->dropColumn(['latitude', 'longitude', 'location_accuracy_meters', 'location_captured_at']);
        });
    }
};
