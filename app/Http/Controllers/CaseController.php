<?php

namespace App\Http\Controllers;

use App\Http\Helpers\OwnDataOnly;
use App\Http\Requests\CaseRequest;
use App\Http\Resources\CaseResource;
use App\Models\DentalEncounterDetail;
use App\Modules\Dental\RootStuffing;
use App\Repositories\CaseRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CaseController extends Controller
{
    /**
     * Create a new controller instance
     */
    public function __construct(private CaseRepository $caseRepository)
    {
        // index method will check permissions inside the method
        $this->middleware('permission:create-case')->only(['store']);
        // $this->middleware('permission:view-clinic-cases')->only(['show']);
        $this->middleware('permission:edit-case')->only(['update', 'updateRootStuffing']);
        // $this->middleware('permission:delete-case')->only(['destroy']);
    }

    /**
     * Display a listing of all cases.
     */
    public function index(Request $request): JsonResponse
    {
        // Check if user has either permission
        $user = Auth::user();
        if (!$user->hasPermissionTo('view-clinic-cases') && !$user->hasPermissionTo('create-bill')) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. You need either view-clinic-cases or create-bill permission.',
            ], 403);
        }

        // create-bill alone is only for picking a case to bill, so it lists one patient's
        // cases at a time instead of every case in the clinic
        if (!$user->hasPermissionTo('view-clinic-cases') && !$request->filled('filter.patient_id')) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Without view-clinic-cases, cases can only be listed for one patient (filter[patient_id]).',
            ], 403);
        }

        $filters = $request->only([
            'search',
            'filter',
            'sort',
            'include',
        ]);

        $perPage = $request->input('per_page', 15);

        // Multi-tenancy: Database is already isolated by tenant
        // Only filter by doctor_id for regular doctors
        $doctorId = $this->getDoctorIdFilter();

        $cases = $this->caseRepository->getAllWithFilters($filters, $perPage, $doctorId);

        return response()->json([
            'success' => true,
            'message' => 'Cases retrieved successfully',
            'data' => CaseResource::collection($cases),
            'pagination' => [
                'total' => $cases->total(),
                'per_page' => $cases->perPage(),
                'current_page' => $cases->currentPage(),
                'last_page' => $cases->lastPage(),
                'from' => $cases->firstItem(),
                'to' => $cases->lastItem(),
            ],
        ]);
    }

    /**
     * Store a newly created case in storage.
     */
    public function store(CaseRequest $request): JsonResponse
    {
        try {
            $case = $this->caseRepository->create($request->validated());

            return response()->json([
                'success' => true,
                'message' => 'Case created successfully',
                'data' => new CaseResource($case->load(['patient', 'doctor', 'category', 'status'])),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Display the specified case.
     */
    public function show(int $id): JsonResponse
    {
        // Same rule as index: viewing cases, or billing them
        $user = Auth::user();
        if (!$user->hasPermissionTo('view-clinic-cases') && !$user->hasPermissionTo('create-bill')) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. You need either view-clinic-cases or create-bill permission.',
            ], 403);
        }

        // Multi-tenancy: Database is already isolated by tenant
        $doctorId = $this->getDoctorIdFilter();
        $case = $this->caseRepository->getById($id, $doctorId);

        if (!$case) {
            return response()->json([
                'success' => false,
                'message' => 'Case not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Case retrieved successfully',
            'data' => new CaseResource($case),
        ]);
    }

    /**
     * Update the specified case in storage.
     */
    public function update(CaseRequest $request, int $id): JsonResponse
    {
        try {
            // A case the doctor isn't shown (doctors_own_data_only) is not found for them
            $case = $this->caseRepository->getById($id, OwnDataOnly::doctorId(Auth::user()));

            if (!$case) {
                return response()->json([
                    'success' => false,
                    'message' => 'Case not found',
                ], 404);
            }

            $updated = $this->caseRepository->update($id, $request->validated());

            return response()->json([
                'success' => true,
                'message' => 'Case updated successfully',
                'data' => new CaseResource($updated),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Save a case's root canal record (Access Opening and Obturation canals).
     *
     * Only root_stuffing changes. A full case update is not used for this because
     * CaseRequest fills in a default status and date for fields that are not sent.
     */
    public function updateRootStuffing(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(RootStuffing::rules());

        $case = $this->caseRepository->getById($id, $this->getDoctorIdFilter());

        if (!$case) {
            return response()->json([
                'success' => false,
                'message' => 'Case not found',
            ], 404);
        }

        $rootStuffing = RootStuffing::encode($validated);

        DB::transaction(function () use ($case, $rootStuffing) {
            $case->root_stuffing = $rootStuffing;
            $case->save();

            // Keep the normalized dental table in step with the cases column.
            if ($rootStuffing !== null) {
                DentalEncounterDetail::updateOrCreate(['case_id' => $case->id], ['root_stuffing' => $rootStuffing]);
            } else {
                DentalEncounterDetail::where('case_id', $case->id)->update(['root_stuffing' => null]);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Root canal record saved',
            'data' => [
                'id' => $case->id,
                'root_stuffing' => $rootStuffing,
            ],
        ]);
    }

    /**
     * Remove the specified case from storage (soft delete).
     */
    public function destroy(int $id): JsonResponse
    {
        try {
            $case = $this->caseRepository->getById($id, OwnDataOnly::doctorId(Auth::user()));

            if (!$case) {
                return response()->json([
                    'success' => false,
                    'message' => 'Case not found',
                ], 404);
            }

            $this->caseRepository->delete($id);

            return response()->json([
                'success' => true,
                'message' => 'Case deleted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Multi-tenancy: Database is already isolated by tenant via middleware.
     * We only need to filter by doctor for regular doctors who should only see their own cases.
     *
     * NOTE: doctor_bills_isolation does NOT filter the case list.
     *       It only hides price/bills inside CaseResource for non-owned cases.
     *
     * - Super Doctor / Secretary / Admin → null (see all cases)
     * - Doctor while the clinic's doctors_own_data_only is on → user_id (own cases only)
     * - Doctor with view-clinic-cases permission → null (see all cases)
     * - Doctor without view-clinic-cases permission → user_id (own cases only)
     */
    private function getDoctorIdFilter(): ?int
    {
        $user = Auth::user();

        // Admins always see all cases
        if ($user->hasRole('clinic_super_doctor') || $user->hasRole('secretary') || $user->hasRole('super_admin')) {
            return null;
        }

        // The clinic shows each doctor only their own cases, whatever their permissions
        if ($ownDoctorId = OwnDataOnly::doctorId($user)) {
            return $ownDoctorId;
        }

        // Doctor with view-clinic-cases permission sees all cases
        if ($user->hasPermissionTo('view-clinic-cases')) {
            return null;
        }

        // Doctor without permission sees only their own cases
        if ($user->hasRole('doctor')) {
            return $user->id;
        }

        return null;
    }
}
