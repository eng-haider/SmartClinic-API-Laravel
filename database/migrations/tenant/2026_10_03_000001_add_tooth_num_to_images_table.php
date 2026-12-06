<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Skip when the column is already there (database copied from another clinic)
        if (Schema::hasColumn('images', 'tooth_num')) {
            return;
        }

        Schema::table('images', function (Blueprint $table) {
            $table->string('tooth_num', 100)->nullable()->after('alt_text');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('images', function (Blueprint $table) {
            $table->dropColumn('tooth_num');
        });
    }
};
