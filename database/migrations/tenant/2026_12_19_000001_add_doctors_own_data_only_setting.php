<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add the doctors_own_data_only setting to existing tenant databases.
 *
 * Defaults to off, so doctors keep seeing what their permissions allow until a
 * clinic admin switches it on in Settings.
 *
 * Safe to run multiple times - it never overwrites a value already set.
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('clinic_settings')
            ->where('setting_key', 'doctors_own_data_only')
            ->exists();

        if ($exists) {
            return;
        }

        DB::table('clinic_settings')->insert([
            'setting_key' => 'doctors_own_data_only',
            'setting_value' => '0',
            'setting_type' => 'boolean',
            'description' => 'Each doctor sees only their own cases (and the payments on them) and their own expenses. Only clinic admins can change it; admins and secretaries are not limited.',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('clinic_settings')
            ->where('setting_key', 'doctors_own_data_only')
            ->delete();
    }
};
