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
        // Some clinic databases already have the column without this migration
        // recorded (copied from another clinic), so only add what is missing
        if (Schema::hasColumn('case_categories', 'is_orthodontic')) {
            return;
        }

        Schema::table('case_categories', function (Blueprint $table) {
            $table->boolean('is_orthodontic')->default(0)->after('category_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('case_categories', function (Blueprint $table) {
            $table->dropColumn('is_orthodontic');
        });
    }
};
