<?php

namespace App\Http\Controllers;

use App\Models\CaseModel;
use App\Models\Image;
use App\Models\Note;
use App\Models\Patient;
use App\Models\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Patient lookup for a clinic's own website, e.g. the International Specialized
 * Center's isdentalcenter.com/patient-lookup?code=<card number>&phone=<phone>,
 * which its patient card's QR opens.
 *
 * Unlike the token portal (PublicPatientController) this shows the patient's
 * full file, the way the clinic's site showed it from the previous system, so
 * it is gated three ways: only clinics on the allow-list, only with the
 * patient's phone, and with the shared key when one is configured.
 *
 * The response keeps the previous system's shape, so the site renders it as is.
 */
class PublicPatientLookupController extends Controller
{
    /** Every noteable/imageable type a case may carry (see the morph map). */
    private const CASE_TYPES = ['Case', 'CaseModel', 'App\\Models\\CaseModel', 'App\\Models\\Case'];
    private const PATIENT_TYPES = ['Patient', 'App\\Models\\Patient'];

    /** Fewer trailing digits than this cannot tell patients apart. */
    private const MIN_PHONE_DIGITS = 7;

    public function lookup(Request $request): JsonResponse
    {
        if (!$this->clinicAllowed() || !$this->keyAccepted($request)) {
            return $this->notFound();
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'phone_number' => ['required', 'string', 'max:30'],
        ]);

        $patient = $this->findPatient($data['code'], $data['phone_number']);
        if (!$patient) {
            return $this->notFound();
        }

        $cases = $patient->cases()
            ->with(['category:id,name,name_en,name_ar', 'doctor:id,name'])
            ->orderByDesc('case_date')
            ->orderByDesc('created_at')
            ->get();
        $notes = Note::query()
            ->whereIn('noteable_type', self::CASE_TYPES)
            ->whereIn('noteable_id', $cases->pluck('id'))
            ->orderBy('created_at')
            ->get()
            ->groupBy('noteable_id');
        $reservations = $patient->reservations()
            ->with('doctor:id,name')
            ->orderBy('reservation_start_date')
            ->orderBy('reservation_from_time')
            ->get();

        return response()->json([
            'success' => true,
            // Tells the site the photos are signed links to fetch directly, and
            // that the previous system's teeth chart does not have this patient.
            'source' => 'smartclinic',
            'patient' => [
                'id' => $patient->id,
                'name' => $patient->name,
                'age' => $patient->age,
                'phone' => $patient->phone,
                'email' => null,
                'sex' => $patient->sex,
                'birth_date' => $patient->birth_date?->format('Y-m-d'),
                'address' => $patient->address,
                'systemic_conditions' => $patient->systemic_conditions,
                'created_at' => $patient->created_at?->toIso8601String(),
            ],
            'cases' => $cases->map(fn (CaseModel $case) => [
                'id' => $case->id,
                'category' => $case->category?->name ?: $case->category?->name_ar,
                'tooth_number' => $case->tooth_num,
                'created_at' => ($case->case_date ?? $case->created_at)?->format('Y-m-d'),
                'doctor' => $case->doctor?->name,
                'notes' => $case->notes,
                'sessions' => $notes->get($case->id, collect())->map(fn (Note $note) => [
                    'note' => $note->content,
                    'created_at' => $note->created_at?->toIso8601String(),
                ])->values(),
            ])->values(),
            'images' => $this->images($patient, $cases),
            'reservations' => $reservations->map(fn (Reservation $reservation) => [
                'reservation_start_date' => $reservation->reservation_start_date?->format('Y-m-d'),
                'reservation_end_date' => $reservation->reservation_end_date?->format('Y-m-d'),
                'reservation_from_time' => $reservation->reservation_from_time,
                'reservation_to_time' => $reservation->reservation_to_time,
                'is_waiting' => (bool) $reservation->is_waiting,
                'doctor' => $reservation->doctor?->name,
            ])->values(),
            'cases_count' => $cases->count(),
            'reservations_count' => $reservations->count(),
        ])->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    private function clinicAllowed(): bool
    {
        $clinic = tenant()?->getTenantKey();

        return $clinic !== null
            && in_array((string) $clinic, (array) config('services.patient_lookup.tenants', []), true);
    }

    private function keyAccepted(Request $request): bool
    {
        $key = (string) config('services.patient_lookup.key', '');

        return $key === '' || hash_equals($key, (string) $request->header('X-Lookup-Key', ''));
    }

    /**
     * The code is the number on the patient's card: the one from the previous
     * system (qr_code) or, for patients without one, their id here. The phone (either of the
     * patient's numbers, written any way: 0771…, +964 771…, 964771…) proves the
     * person asking holds the card.
     */
    private function findPatient(string $code, string $phone): ?Patient
    {
        $given = self::phoneKey($phone);
        if ($given === null) {
            return null;
        }

        $candidates = Patient::where('qr_code', $code)->get();
        if (ctype_digit($code) && ($byId = Patient::find((int) $code))) {
            $candidates->push($byId);
        }

        foreach ($candidates as $patient) {
            foreach ([$patient->phone, $patient->phone2] as $stored) {
                $key = self::phoneKey((string) $stored);
                if ($key !== null && hash_equals($key, $given)) {
                    return $patient;
                }
            }
        }

        return null;
    }

    /** The national part of a phone number: its last ten digits. */
    private static function phoneKey(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return strlen($digits) >= self::MIN_PHONE_DIGITS ? substr($digits, -10) : null;
    }

    /**
     * Gallery photos and case photos, as short-lived signed links. Profile
     * pictures are not clinical photos and stay out.
     *
     * @return array<int, array<string, mixed>>
     */
    private function images(Patient $patient, Collection $cases): array
    {
        return Image::query()
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->whereIn('imageable_type', self::PATIENT_TYPES)->where('imageable_id', $patient->id))
                ->orWhere(fn ($q) => $q->whereIn('imageable_type', self::CASE_TYPES)->whereIn('imageable_id', $cases->pluck('id'))))
            ->where(fn ($query) => $query->whereNull('type')->orWhere('type', '!=', 'profile'))
            ->ordered()
            ->orderBy('created_at')
            ->get()
            ->map(fn (Image $image) => ['path' => $image->url, 'direct' => true])
            ->values()
            ->all();
    }

    private function notFound(): JsonResponse
    {
        // The same answer whatever failed, so the endpoint never confirms that
        // a patient id exists or that a clinic uses it.
        return response()->json([
            'success' => false,
            'message' => 'لم يتم العثور على المراجع. تأكد من الرمز ورقم الهاتف.',
        ], 404)->header('Cache-Control', 'no-store, private');
    }
}
