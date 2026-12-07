<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('bow_tbl_assistance_types')) {
            Schema::create('bow_tbl_assistance_types', function (Blueprint $table) {
                $table->increments('assistance_id');
                $table->string('assistance_name', 150)->unique('uq_assistance_name');
                $table->enum('status', ['ACTIVE', 'INACTIVE'])->default('ACTIVE');
                $table->timestamps();
            });
        }

        $now = now();
        $names = [
            'Tupad',
            'Financial assistance',
            'Burial assistance',
            'Mortuary assistance',
            'Medicine assistance',
            'Medical assistance',
            'Sari sari store dagdag puhunan',
            'Nego kart',
        ];
        DB::table('bow_tbl_assistance_types')->insertOrIgnore(array_map(fn (string $name) => [
            'assistance_name' => $name,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ], $names));
    }

    public function down(): void
    {
        Schema::dropIfExists('bow_tbl_assistance_types');
    }
};
