<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The patient raffle page is now on by default: switch it on for every existing
 * clinic (2026_12_24_000001 added the setting switched off).
 *
 * Runs once per tenant, so a clinic that switches it off afterwards keeps it off.
 */
return new class extends Migration
{
    public function up(): void
    {
        $updated = DB::table('clinic_settings')
            ->where('setting_key', 'enable_patient_raffle')
            ->update(['setting_value' => '1', 'updated_at' => now()]);

        if ($updated) {
            return;
        }

        DB::table('clinic_settings')->insert([
            'setting_key' => 'enable_patient_raffle',
            'setting_value' => '1',
            'setting_type' => 'boolean',
            'description' => 'Patient raffle page: a winner drawn at random among patients whose total bills reach an amount. Off hides the page.',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Which clinics had it off before is not recorded, so nothing is reverted.
    }
};
