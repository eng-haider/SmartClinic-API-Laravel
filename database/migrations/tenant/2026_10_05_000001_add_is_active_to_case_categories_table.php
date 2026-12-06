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
        if (Schema::hasColumn('case_categories', 'is_active')) {
            return;
        }

        Schema::table('case_categories', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('is_orthodontic');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('case_categories', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
