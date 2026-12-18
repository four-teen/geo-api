<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bow_tbl_recipients', function (Blueprint $table) {
            $table->boolean('is_deceased')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bow_tbl_recipients', function (Blueprint $table) {
            $table->dropColumn('is_deceased');
        });
    }
};
