<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The card number a patient had in the old system (patients.qr_code there). Text, not a
     * number: some codes start with a zero or a letter ("f5379626").
     */
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->string('qr_code', 50)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropIndex(['qr_code']);
            $table->dropColumn('qr_code');
        });
    }
};
