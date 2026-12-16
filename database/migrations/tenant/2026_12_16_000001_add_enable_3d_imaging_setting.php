<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add the enable_3d_imaging setting to existing tenant databases.
 *
 * Defaults to off, so no clinic sees the "3D Imaging" tab on the patient page
 * until an administrator switches it on in Settings.
 *
 * Safe to run multiple times - it never overwrites a value already set. The
 * down() only removes the switch; scans and plans are never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('clinic_settings')
            ->where('setting_key', 'enable_3d_imaging')
            ->exists();

        if ($exists) {
            return;
        }

        DB::table('clinic_settings')->insert([
            'setting_key' => 'enable_3d_imaging',
            'setting_value' => '0',
            'setting_type' => 'boolean',
            'description' => '3D Imaging (experimental): CBCT scans on the patient page, opened in the implant planner',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('clinic_settings')
            ->where('setting_key', 'enable_3d_imaging')
            ->delete();
    }
};
