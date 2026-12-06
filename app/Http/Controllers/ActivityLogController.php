<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\CaseModel;
use App\Models\Image;
use App\Models\Note;
use App\Models\Patient;
use App\Models\Recipe;
use App\Models\Reservation;
use App\Models\User;
use App\Services\ActivityLogFormatter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;

/**
 * The clinic's activity log (who created, changed, deleted or restored what), for the
 * Activity Log page. Only the clinic's owner (clinic_super_doctor) and platform admins
 * may read it: it shows every staff member's changes, including payments.
 * Entries are written by App\Traits\RecordsActivity.
 */
class ActivityLogController extends Controller
{
    private const ROLES = ['clinic_super_doctor', 'super_admin'];

    public function index(Request $request, ActivityLogFormatter $formatter): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($request)) {
            return $denied;
        }

        $filters = $request->validate([
            'type' => 'nullable|string|max:64',
            'event' => 'nullable|in:created,updated,deleted,restored',
            'causer_id' => 'nullable|integer',
            'subject_type' => 'nullable|string|max:255|required_with:subject_id',
            'subject_id' => 'nullable|integer|required_with:subject_type',
            'patient_id' => 'nullable|integer',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $perPage = (int) ($filters['per_page'] ?? 25);

        // A clinic whose migrations have not run yet has no log: an empty page, not an error
        if (!$this->logTableExists()) {
            return $this->page([], 0, $perPage, 1, 1, false);
        }

        $query = Activity::query()->orderByDesc('id');

        if (!empty($filters['type'])) {
            $query->where('log_name', $filters['type']);
        }
        if (!empty($filters['event'])) {
            $query->where('event', $filters['event']);
        }
        if (!empty($filters['causer_id'])) {
            $query->whereIn('causer_type', $this->typesOf(User::class))->where('causer_id', $filters['causer_id']);
        }
        if (!empty($filters['subject_type'])) {
            $class = Relation::getMorphedModel($filters['subject_type']) ?? $filters['subject_type'];
            $query->whereIn('subject_type', $this->typesOf($class))->where('subject_id', $filters['subject_id']);
        }
        if (!empty($filters['patient_id'])) {
            $this->wherePatient($query, (int) $filters['patient_id']);
        }
        if (!empty($filters['date_from'])) {
            $query->where('created_at', '>=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $query->where('created_at', '<=', $filters['date_to'] . ' 23:59:59');
        }

        $page = $query->paginate($perPage);

        return $this->page(
            $formatter->format($page->getCollection(), $this->locale($request)),
            $page->total(),
            $page->perPage(),
            $page->currentPage(),
            $page->lastPage(),
        );
    }

    /**
     * Choices for the page's filters: the clinic's staff and the record types logged so far.
     */
    public function options(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessOwner($request)) {
            return $denied;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'users' => User::withTrashed()->orderBy('name')->get(['id', 'name']),
                'types' => $this->logTableExists()
                    ? Activity::query()->whereNotNull('log_name')->distinct()->orderBy('log_name')->pluck('log_name')
                    : [],
                'events' => ['created', 'updated', 'deleted', 'restored'],
            ],
        ]);
    }

    /**
     * Everything about one patient: the patient record and its cases, payments,
     * appointments, prescriptions, notes and images (deleted ones included).
     */
    private function wherePatient(Builder $query, int $patientId): void
    {
        $caseIds = DB::table('cases')->where('patient_id', $patientId)->pluck('id')->all();
        $caseTypes = $this->typesOf(CaseModel::class);
        $patientTypes = $this->typesOf(Patient::class);

        $query->where(function (Builder $q) use ($patientId, $caseIds, $caseTypes, $patientTypes) {
            $q->where(fn ($q) => $q->whereIn('subject_type', $patientTypes)->where('subject_id', $patientId));

            foreach ([Bill::class => 'bills', Reservation::class => 'reservations', Recipe::class => 'recipes'] as $class => $table) {
                $q->orWhere(fn ($q) => $q->whereIn('subject_type', $this->typesOf($class))
                    ->whereIn('subject_id', DB::table($table)->select('id')->where('patient_id', $patientId)));
            }

            $q->orWhere(fn ($q) => $q->whereIn('subject_type', $this->typesOf(Image::class))
                ->whereIn('subject_id', DB::table('images')->select('id')->where(function ($images) use ($patientId, $caseIds, $caseTypes, $patientTypes) {
                    $images->where(fn ($i) => $i->whereIn('imageable_type', $patientTypes)->where('imageable_id', $patientId));
                    if ($caseIds) {
                        $images->orWhere(fn ($i) => $i->whereIn('imageable_type', $caseTypes)->whereIn('imageable_id', $caseIds));
                    }
                })));

            if ($caseIds) {
                $q->orWhere(fn ($q) => $q->whereIn('subject_type', $caseTypes)->whereIn('subject_id', $caseIds));
                $q->orWhere(fn ($q) => $q->whereIn('subject_type', $this->typesOf(Note::class))
                    ->whereIn('subject_id', DB::table('notes')->select('id')->whereIn('noteable_type', $caseTypes)->whereIn('noteable_id', $caseIds)));
            }
        });
    }

    /**
     * Every type string a model can be stored under: its morph map aliases and its class name.
     */
    private function typesOf(string $class): array
    {
        $aliases = array_keys(array_filter(Relation::morphMap(), fn ($mapped) => $mapped === $class));

        return array_values(array_unique([...$aliases, $class]));
    }

    private function denyUnlessOwner(Request $request): ?JsonResponse
    {
        if ($request->user()?->hasAnyRole(self::ROLES)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'You do not have permission to perform this action',
        ], 403);
    }

    private function logTableExists(): bool
    {
        return Schema::hasTable(config('activitylog.table_name', 'activity_log'));
    }

    /**
     * Names of statuses and categories: English for English screens, Arabic otherwise.
     */
    private function locale(Request $request): string
    {
        return str_starts_with(strtolower((string) $request->header('Accept-Language', 'ar')), 'en') ? 'en' : 'ar';
    }

    private function page(array $data, int $total, int $perPage, int $currentPage, int $lastPage, bool $ready = true): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'pagination' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $currentPage,
                'last_page' => $lastPage,
            ],
            // false until this clinic's migrations created the log table
            'ready' => $ready,
        ]);
    }
}
