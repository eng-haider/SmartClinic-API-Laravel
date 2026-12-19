<?php

namespace App\Http\Helpers;

use App\Models\User;
use App\Repositories\ClinicSettingRepository;

/**
 * The doctors_own_data_only clinic setting. While it is on, a doctor sees only their own
 * cases (with the payments on them) and their own expenses, whatever permissions they
 * were given. Clinic admins and secretaries are never limited by it.
 */
class OwnDataOnly
{
    /**
     * The roles that may turn the setting on or off.
     */
    public const MANAGER_ROLES = ['clinic_super_doctor', 'super_admin'];

    /**
     * The doctor whose data alone the user may see, or null when they see the whole clinic.
     */
    public static function doctorId(?User $user): ?int
    {
        if (! $user || ! $user->hasRole('doctor') || $user->hasAnyRole(['clinic_super_doctor', 'secretary', 'super_admin'])) {
            return null;
        }

        return ClinicSwitch::isOn(ClinicSettingRepository::DOCTORS_OWN_DATA_ONLY_KEY) ? (int) $user->id : null;
    }

    public static function canChange(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::MANAGER_ROLES);
    }
}
