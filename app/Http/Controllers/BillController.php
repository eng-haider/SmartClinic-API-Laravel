<?php

namespace App\Http\Controllers;

use App\Http\Helpers\BillsIsolationHelper;
use App\Http\Helpers\OwnDataOnly;
use App\Http\Requests\BillRequest;
use App\Http\Resources\BillResource;
use App\Http\Controllers\Traits\DoctorFilterTrait;
use App\Http\Requests\BillingOverviewRequest;

use App\Repositories\BillingOverviewRepository;
use App\Repositories\BillRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BillController extends Controller
{
    use DoctorFilterTrait;

    /**
     * Create a new controller instance
     */
    public function __construct(private BillRepository $billRepository)
    {
        $this->middleware('permission:view-all-bills')->only(['index', 'show', 'statistics', 'patientBalances', 'payments', 'patientBillHistory']);
        $this->middleware('permission:create-bill')->only(['store']);
        $this->middleware('permission:edit-bill')->only(['update', 'markAsPaid', 'markAsUnpaid']);
        $this->middleware('permission:delete-bill')->only(['destroy']);
    }

    public function patientBalances(BillingOverviewRequest $request, BillingOverviewRepository $overview): JsonResponse
    {
        return $this->overviewResponse($overview->patientBalances($this->overviewFilters($request)));
    }

    public function payments(BillingOverviewRequest $request, BillingOverviewRepository $overview): JsonResponse
    {
        return $this->overviewResponse($overview->payments($this->overviewFilters($request)), true);
    }

    public function patientBillHistory(BillingOverviewRequest $request, int $patientId, BillingOverviewRepository $overview): JsonResponse
    {
        return $this->overviewResponse($overview->patientBills($patientId, $this->overviewFilters($request)), true);
    }

    /**
     * The overview filters, limited to the doctor's own cases when the clinic's
     * doctor_bills_isolation setting applies to them, whatever doctor_id they send
     * (as in index() and statistics()). Everyone else may use ?doctor_id=.
     */
    private function overviewFilters(BillingOverviewRequest $request): array
    {
        $filters = $request->validated();
        $ownDoctorId = $this->getBillsDoctorIdFilter();

        if ($ownDoctorId !== null) {
            $filters['doctor_id'] = $ownDoctorId;
        }

        return $filters;
    }

    private function overviewResponse(array $result, bool $bills = false): JsonResponse
    {
        $records = $result['records'];
        $response = [
            'success' => true,
            'data' => $bills ? BillResource::collection($records) : $records->items(),
            'pagination' => [
                'total' => $records->total(),
                'per_page' => $records->perPage(),
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'from' => $records->firstItem(),
                'to' => $records->lastItem(),
            ],
        ];
        if (isset($result['summary'])) {
            $response['summary'] = $result['summary'];
        }
        if (isset($result['patient_balance'])) {
            $response['patient_balance'] = $result['patient_balance'];
        }

        return response()->json($response);
    }

    /**
     * Display a listing of bills.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = $request->input('per_page', 15);

        // Respects the clinic's doctor_bills_isolation setting
        $doctorId = $this->getBillsDoctorIdFilter();

        $bills = $this->billRepository->getAllWithFilters([], $perPage, $doctorId);

        return response()->json([
            'success'    => true,
            'message'    => 'Bills retrieved successfully',
            'data'       => BillResource::collection($bills),
            'pagination' => [
                'total'        => $bills->total(),
                'per_page'     => $bills->perPage(),
                'current_page' => $bills->currentPage(),
                'last_page'    => $bills->lastPage(),
                'from'         => $bills->firstItem(),
                'to'           => $bills->lastItem(),
            ],
        ]);
    }

    /**
     * Store a newly created bill.
     */
    public function store(BillRequest $request): JsonResponse
    {
        try {
            $bill = $this->billRepository->create($request->validated());

            return response()->json([
                'success' => true,
                'message' => 'Bill created successfully',
                'data'    => new BillResource($bill->load(['patient', 'doctor'])),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Display the specified bill.
     */
    public function show(int $id): JsonResponse
    {
        $bill = $this->billRepository->getById($id);

        if (!$bill || $this->doctorCannotAccessBill($bill)) {
            return response()->json([
                'success' => false,
                'message' => 'Bill not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Bill retrieved successfully',
            'data'    => new BillResource($bill),
        ]);
    }

    /**
     * Update the specified bill.
     */
    public function update(BillRequest $request, int $id): JsonResponse
    {
        try {
            $data = $request->validated();

            // price and bill_date can only be updated for case bills
            if (array_key_exists('price', $data) || array_key_exists('bill_date', $data)) {
                $bill = $this->billRepository->getById($id);

                if (!$bill || $this->doctorCannotAccessBill($bill)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Bill not found',
                    ], 404);
                }

                if (!in_array($bill->billable_type, ['Case', 'CaseModel', 'App\Models\Case', 'App\Models\CaseModel'])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'price and bill_date can only be updated for case bills',
                    ], 422);
                }
            }

            // Check ownership before updating
            $bill = $this->billRepository->getById($id);
            if (!$bill || $this->doctorCannotAccessBill($bill)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Bill not found',
                ], 404);
            }

            $bill = $this->billRepository->update($id, $data);

            return response()->json([
                'success' => true,
                'message' => 'Bill updated successfully',
                'data'    => new BillResource($bill),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Remove the specified bill.
     */
    public function destroy(int $id): JsonResponse
    {
        try {
            $bill = $this->billRepository->getById($id);

            if (!$bill || $this->doctorCannotAccessBill($bill)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Bill not found',
                ], 404);
            }

            $this->billRepository->delete($id);

            return response()->json([
                'success' => true,
                'message' => 'Bill deleted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    /**
     * Mark bill as paid.
     */
    public function markAsPaid(int $id): JsonResponse
    {
        try {
            $bill = $this->billRepository->getById($id);

            if (!$bill || $this->doctorCannotAccessBill($bill)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Bill not found',
                ], 404);
            }

            $bill = $this->billRepository->markAsPaid($id);

            return response()->json([
                'success' => true,
                'message' => 'Bill marked as paid successfully',
                'data'    => new BillResource($bill),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    /**
     * Mark bill as unpaid.
     */
    public function markAsUnpaid(int $id): JsonResponse
    {
        try {
            $bill = $this->billRepository->getById($id);

            if (!$bill || $this->doctorCannotAccessBill($bill)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Bill not found',
                ], 404);
            }

            $bill = $this->billRepository->markAsUnpaid($id);

            return response()->json([
                'success' => true,
                'message' => 'Bill marked as unpaid successfully',
                'data'    => new BillResource($bill),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    /**
     * Get bills by patient.
     */
    public function byPatient(Request $request, int $patientId): JsonResponse
    {
        // The patient page sums this list as "paid", so return every bill by default:
        // a 15-row page silently dropped older payments from the patient's balance.
        $perPage  = (int) $request->input('per_page', 1000);

        // doctors_own_data_only: the page lists only the doctor's cases, so it gets every
        // payment on those cases (a secretary's too) and none on other doctors' cases.
        $caseDoctorId = OwnDataOnly::doctorId(Auth::user());
        $doctorId = $caseDoctorId === null ? $this->getBillsDoctorIdFilter() : null;

        $bills = $this->billRepository->getByPatient($patientId, $perPage, $doctorId, $caseDoctorId);

        return response()->json([
            'success'    => true,
            'message'    => 'Patient bills retrieved successfully',
            'data'       => BillResource::collection($bills),
            'pagination' => [
                'total'        => $bills->total(),
                'per_page'     => $bills->perPage(),
                'current_page' => $bills->currentPage(),
                'last_page'    => $bills->lastPage(),
                'from'         => $bills->firstItem(),
                'to'           => $bills->lastItem(),
            ],
        ]);
    }

    /**
     * Get bill statistics.
     */
    public function statistics(Request $request): JsonResponse
    {
        $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date|after_or_equal:date_from',
            'doctor_id' => 'nullable|integer|exists:users,id',
            'department_id' => 'nullable|integer|min:1',
        ]);

        $filters = [
            'date_from' => $request->input('date_from'),
            'date_to'   => $request->input('date_to'),
            'department_id' => $request->input('department_id'),
        ];

        // Respects the clinic's doctor_bills_isolation setting
        $doctorId = $this->getBillsDoctorIdFilter();
        if (!$doctorId && $request->has('doctor_id') && $request->input('doctor_id')) {
            $doctorId = $request->input('doctor_id');
        }

        $statistics = $this->billRepository->getStatisticsWithFilters($filters, 15, $doctorId);

        return response()->json([
            'success' => true,
            'message' => 'Bill statistics retrieved successfully',
            'data'    => $statistics,
            'filters' => $filters,
            'debug'   => [
                'doctor_id_filter'   => $doctorId,
                'user_id'            => auth()->id(),
                'has_view_all_bills' => auth()->user()->hasPermissionTo('view-all-bills'),
            ],
        ]);
    }

    /**
     * Returns true if the current user is a doctor with isolation ON
     * and the bill does NOT belong to them.
     *
     * Used to gate show / update / markAsPaid / markAsUnpaid / destroy.
     * Admins and super-doctors are never blocked.
     */
    private function doctorCannotAccessBill(\App\Models\Bill $bill): bool
    {
        $user = Auth::user();

        // Admins / super-doctors / secretaries can always access any bill
        if (
            $user->hasRole('clinic_super_doctor') ||
            $user->hasRole('secretary') ||
            $user->hasRole('super_admin')
        ) {
            return false;
        }

        // Plain doctor + isolation ON → block if bill doesn't belong to them
        if ($user->hasRole('doctor') && BillsIsolationHelper::isEnabled()) {
            return (int) $bill->doctor_id !== (int) $user->id;
        }

        return false;
    }
}
