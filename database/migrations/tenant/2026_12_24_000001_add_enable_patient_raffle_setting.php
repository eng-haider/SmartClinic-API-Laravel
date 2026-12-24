<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add the enable_patient_raffle setting to existing tenant databases.
 *
 * Defaults to off: the patient raffle page (a winner drawn among patients whose
 * total bills reach an amount) shows in the menu once a clinic switches it on.
 *
 * Safe to run multiple times - it never overwrites a value already set.
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('clinic_settings')
            ->where('setting_key', 'enable_patient_raffle')
            ->exists();

        if ($exists) {
            return;
        }

        DB::table('clinic_settings')->insert([
            'setting_key' => 'enable_patient_raffle',
            'setting_value' => '0',
            'setting_type' => 'boolean',
            'description' => 'Patient raffle page: a winner drawn at random among patients whose total bills reach an amount. Off hides the page.',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('clinic_settings')
            ->where('setting_key', 'enable_patient_raffle')
            ->delete();
    }
};
