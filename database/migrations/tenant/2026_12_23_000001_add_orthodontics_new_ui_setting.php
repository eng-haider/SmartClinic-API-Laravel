<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add the orthodontics_new_ui setting to existing tenant databases.
 *
 * Defaults to off, so clinics keep the patient page's orthodontic notes box as
 * they know it until an admin switches the new layout on in Settings (a summary
 * card, and follow-up sessions added in the «تحليل التقويم» window).
 *
 * Safe to run multiple times - it never overwrites a value already set.
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('clinic_settings')
            ->where('setting_key', 'orthodontics_new_ui')
            ->exists();

        if ($exists) {
            return;
        }

        DB::table('clinic_settings')->insert([
            'setting_key' => 'orthodontics_new_ui',
            'setting_value' => '0',
            'setting_type' => 'boolean',
            'description' => 'New orthodontics layout on the patient page: a summary card per orthodontic case, with follow-up sessions added in the orthodontics window. Off keeps the notes box under the case.',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('clinic_settings')
            ->where('setting_key', 'orthodontics_new_ui')
            ->delete();
    }
};
