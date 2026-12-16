<?php

namespace Database\Seeders\Concerns;

/**
 * The old app stores a patient's sex as 1 = male and 0 = female. The new app uses
 * 1 = male and 2 = female (PatientRequest: in:1,2) and treats any other value as
 * unknown: no sex_label, left out of the gender report, «السيد» on the printed card.
 */
trait MapsOldPatientSex
{
    protected function mapOldSex($sex): ?int
    {
        return match ((string) $sex) {
            '1' => 1,
            '0', '2' => 2,
            default => null,
        };
    }
}
