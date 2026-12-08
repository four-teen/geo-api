<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bow_tbl_household_assistance_visits', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('household_id');
            $table->unsignedBigInteger('recorded_by');
            $table->string('recorded_by_name');
            $table->dateTime('recorded_at');
            $table->uuid('request_id');
            $table->char('request_hash', 64);
            $table->unique(['household_id', 'request_id'], 'uq_household_assistance_request');
            $table->index(['household_id', 'recorded_at', 'id'], 'idx_household_assistance_history');
        });

        Schema::create('bow_tbl_household_assistance_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')->constrained('bow_tbl_household_assistance_visits');
            $table->unsignedInteger('assistance_id');
            $table->string('assistance_name', 150);
            $table->unsignedBigInteger('recipient_id')->nullable();
            $table->string('recipient_name', 510)->nullable();
            $table->unsignedInteger('recipient_barangay_id')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->decimal('amount', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bow_tbl_household_assistance_items');
        Schema::dropIfExists('bow_tbl_household_assistance_visits');
    }
};
