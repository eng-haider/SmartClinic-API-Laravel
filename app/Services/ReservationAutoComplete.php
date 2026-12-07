<?php

namespace App\Services;

use App\Http\Helpers\ClinicSwitch;
use App\Models\Reservation;
use App\Repositories\ClinicSettingRepository;
use Illuminate\Support\Facades\Log;

/**
 * For clinics with the auto_complete_reservation setting: once a patient is
 * seen (a case, bill or prescription is added for them), their reservation for
 * today is marked completed, so staff don't have to do it by hand.
 */
class ReservationAutoComplete
{
    /** Seeded reservation statuses */
    public const COMPLETED_STATUS_ID = 3;
    public const CANCELLED_STATUS_ID = 4;

    /**
     * Complete the patient's open reservations for today. When the record has a
     * doctor and the patient is booked with that doctor today, only those are
     * completed; otherwise every open reservation of the day is.
     */
    public static function forPatient(?int $patientId, ?int $doctorId = null): void
    {
        if (!$patientId || !ClinicSwitch::isOn(ClinicSettingRepository::AUTO_COMPLETE_RESERVATION_KEY)) {
            return;
        }

        // Never let this break saving the case, bill or prescription itself
        try {
            $open = Reservation::where('patient_id', $patientId)
                ->whereDate('reservation_start_date', now()->toDateString())
                ->where(function ($query) {
                    $query->whereNull('status_id')
                        ->orWhereNotIn('status_id', [self::COMPLETED_STATUS_ID, self::CANCELLED_STATUS_ID]);
                })
                ->get();

            $withDoctor = $doctorId ? $open->where('doctor_id', $doctorId) : collect();
            $toComplete = $withDoctor->isNotEmpty() ? $withDoctor : $open;

            // One by one (not a bulk update) so the activity log records each change
            $toComplete->each(function (Reservation $reservation) {
                $reservation->status_id = self::COMPLETED_STATUS_ID;
                $reservation->save();
            });
        } catch (\Throwable $e) {
            Log::warning('ReservationAutoComplete: could not complete the reservation', [
                'patient_id' => $patientId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
