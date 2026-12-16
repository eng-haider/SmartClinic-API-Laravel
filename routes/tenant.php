<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;
use App\Http\Middleware\InitializeTenancyByHeader;
use App\Http\Middleware\InitializeTenancyByPatientToken;

// Controllers
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillController;
use App\Http\Controllers\PatientController;
use App\Http\Controllers\PatientMergeController;
use App\Http\Controllers\CaseController;
use App\Http\Controllers\CaseCategoryController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\ClinicExpenseController;
use App\Http\Controllers\ClinicExpenseCategoryController;
use App\Http\Controllers\WarehouseItemController;
use App\Http\Controllers\CaseCategoryWarehouseController;
use App\Http\Controllers\ClinicSettingController;
use App\Http\Controllers\ClinicDataExportController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\MedicationController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\DoctorController;
use App\Http\Controllers\SecretaryController;
use App\Http\Controllers\NoteController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\ImagingStudyController;
use App\Http\Controllers\PlannerController;
use App\Http\Controllers\PublicPatientController;
use App\Http\Controllers\PublicPatientLookupController;
use App\Http\Controllers\PublicBookingController;
use App\Http\Controllers\BookingRequestController;
use App\Http\Controllers\PatientPublicProfileController;
use App\Http\Controllers\Report\BillReportController;
use App\Http\Controllers\Report\DashboardReportController;
use App\Http\Controllers\Report\PatientReportController;
use App\Http\Controllers\Report\CaseReportController;
use App\Http\Controllers\Report\ReservationReportController;
use App\Http\Controllers\Report\FinancialReportController;
use App\Http\Controllers\Report\OverviewReportController;
use App\Http\Controllers\Report\DoctorReportController;
use App\Http\Controllers\Report\PatientAccountReportController;
use App\Http\Controllers\Report\CaseCategoryReportController;
use App\Http\Controllers\Report\RevenueReportController;
use App\Http\Controllers\Report\ExpenseReportController;
use App\Http\Controllers\Report\AppointmentReportController;
use App\Http\Controllers\Report\OutstandingBalanceReportController;
use App\Http\Controllers\AIController;
use App\Http\Controllers\AIAgentController;
use App\Http\Middleware\EnsureImagingEnabled;
use App\Http\Middleware\EnsurePlannerToken;
use App\Http\Middleware\EnsureTokenMatchesTenant;
use App\Http\Controllers\AutomationRuleController;
use App\Http\Controllers\AutomationTargetController;
use App\Http\Controllers\MessageTemplateController;
use App\Http\Controllers\MessagingSettingController;
use App\Http\Controllers\ConversationController;

/*
|--------------------------------------------------------------------------
| Tenant Routes
|--------------------------------------------------------------------------
|
| Here you can register the tenant routes for your application.
| These routes are loaded by the TenantRouteServiceProvider.
|
| Feel free to customize them however you want. Good luck!
|
*/

// ============================================
// PUBLIC PATIENT ROUTES (No auth required)
// Tenant resolved automatically from patient token
// Also supports: ?clinic=ID or X-Tenant-ID header
// ============================================
Route::middleware(['api', InitializeTenancyByPatientToken::class])
    ->prefix('api/tenant/public/patients')
    ->group(function () {
        Route::get('/{token}', [PublicPatientController::class, 'show']);
        Route::get('/{token}/cases', [PublicPatientController::class, 'cases']);
        Route::get('/{token}/images', [PublicPatientController::class, 'images']);
        Route::get('/{token}/reservations', [PublicPatientController::class, 'reservations']);
    });

// ============================================
// PUBLIC PATIENT LOOKUP (No auth required)
// A clinic's own website finds a patient by id + phone (its card's QR).
// Clinic from ?clinic=ID or X-Tenant-ID; only clinics allowed in
// config('services.patient_lookup.tenants') get an answer.
// ============================================
Route::middleware(['api', 'throttle:30,1', InitializeTenancyByPatientToken::class])
    ->prefix('api/tenant/public')
    ->group(function () {
        Route::post('/patient-lookup', [PublicPatientLookupController::class, 'lookup']);
    });

// ============================================
// PUBLIC BOOKING (No auth required)
// Clinic website booking page posts here.
// Tenant (clinic) resolved from ?clinic=ID or X-Tenant-ID / X-Clinic-ID header.
// ============================================
Route::middleware(['api', InitializeTenancyByPatientToken::class])
    ->prefix('api/tenant/public')
    ->group(function () {
        Route::post('/booking-requests', [PublicBookingController::class, 'store'])
            ->middleware('throttle:5,1');
        Route::get('/clinic-info', [PublicBookingController::class, 'clinicInfo']);
        Route::get('/booking-slots', [PublicBookingController::class, 'slots'])
            ->middleware('throttle:30,1');
    });

// ============================================
// TENANT API ROUTES (Initialized by Header)
// Use X-Tenant-ID or X-Clinic-ID header
// ============================================
Route::middleware([
    'api',
    InitializeTenancyByHeader::class,
])->prefix('api/tenant')->group(function () {
    
    // Auth routes
    Route::post('auth/register', [AuthController::class, 'register']);
    Route::post('auth/login', [AuthController::class, 'login']);
    
    Route::middleware('jwt')->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/refresh', [AuthController::class, 'refresh']);
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);
        Route::post('auth/profile-photo', [AuthController::class, 'uploadProfilePhoto']);
        Route::delete('auth/profile-photo', [AuthController::class, 'deleteProfilePhoto']);
        Route::post('auth/delete-account', [AuthController::class, 'deleteAccount']);
    });

    // Patient routes
    Route::middleware('jwt')->group(function () {
        Route::apiResource('patients', PatientController::class);
        Route::get('patients/search/phone/{phone}', [PatientController::class, 'searchByPhone']);
        Route::put('patients/{id}/tooth-details', [PatientController::class, 'updateToothDetails']);
        Route::post('patients/{id}/photo', [PatientController::class, 'uploadPhoto']);
        Route::delete('patients/{id}/photo', [PatientController::class, 'deletePhoto']);
        // Merge a duplicate patient into this one (clinics with can_merge_patients)
        Route::get('patients/{id}/merge/{otherId}', [PatientMergeController::class, 'preview'])->whereNumber(['id', 'otherId']);
        Route::post('patients/{id}/merge', [PatientMergeController::class, 'merge'])->whereNumber('id');
        
        // Public Profile Management
        Route::get('patients/{id}/public-profile', [PatientPublicProfileController::class, 'getPublicProfile']);
        Route::post('patients/{id}/public-profile/enable', [PatientPublicProfileController::class, 'enablePublicProfile']);
        Route::post('patients/{id}/public-profile/disable', [PatientPublicProfileController::class, 'disablePublicProfile']);
        Route::post('patients/{id}/public-profile/regenerate-token', [PatientPublicProfileController::class, 'regenerateToken']);
    });

    // Case routes
    Route::middleware('jwt')->group(function () {
        Route::apiResource('cases', CaseController::class);
        // Root canal record (Access Opening / Obturation canals) of a dental case
        Route::put('cases/{id}/root-stuffing', [CaseController::class, 'updateRootStuffing'])->whereNumber('id');
    });

    // Case category routes
    Route::middleware('jwt')->group(function () {
        Route::apiResource('case-categories', CaseCategoryController::class);
        Route::apiResource('departments', DepartmentController::class);
    });

    // Reservation routes
    Route::middleware('jwt')->group(function () {
        // Before apiResource so {reservation} does not swallow it
        Route::get('reservations/available-slots', [ReservationController::class, 'availableSlots']);
        Route::apiResource('reservations', ReservationController::class);
        Route::patch('reservations/{reservation}/status', [ReservationController::class, 'changeStatus']);
    });

    // Booking request routes (public website submissions awaiting staff review)
    Route::middleware('jwt')->group(function () {
        Route::get('booking-requests', [BookingRequestController::class, 'index']);
        Route::get('booking-requests/{id}', [BookingRequestController::class, 'show']);
        Route::post('booking-requests/{id}/approve', [BookingRequestController::class, 'approve']);
        Route::post('booking-requests/{id}/reject', [BookingRequestController::class, 'reject']);
        Route::delete('booking-requests/{id}', [BookingRequestController::class, 'destroy']);
    });

    // Medication library routes
    Route::middleware('jwt')->group(function () {
        Route::get('medications', [MedicationController::class, 'index']);
        Route::post('medications', [MedicationController::class, 'store']);
        Route::delete('medications/{id}', [MedicationController::class, 'destroy']);
    });

    // Recipe routes
    Route::middleware('jwt')->group(function () {
        Route::apiResource('recipes', RecipeController::class);
    });

    // Bill routes
    Route::middleware('jwt')->group(function () {
        Route::get('bills/patient-balances', [BillController::class, 'patientBalances']);
        Route::get('bills/payments', [BillController::class, 'payments']);
        Route::get('bills/patient-balances/{patientId}/bills', [BillController::class, 'patientBillHistory'])->whereNumber('patientId');
        Route::apiResource('bills', BillController::class);
        Route::patch('bills/{id}/mark-paid', [BillController::class, 'markAsPaid']);
        Route::patch('bills/{id}/mark-unpaid', [BillController::class, 'markAsUnpaid']);
        Route::get('bills/patient/{patientId}', [BillController::class, 'byPatient']);
        Route::get('bills/statistics/summary', [BillController::class, 'statistics'])->name('tenant.bills.statistics');
    });

    // Clinic expense routes
    Route::middleware('jwt')->group(function () {
        Route::apiResource('clinic-expense-categories', ClinicExpenseCategoryController::class);
        Route::apiResource('clinic-expenses', ClinicExpenseController::class);
        Route::get('clinic-expenses-summary', [ClinicExpenseController::class, 'summary']);
        Route::post('clinic-expenses/bulk-mark-paid', [ClinicExpenseController::class, 'markAsPaidByDateRange']);
    });

    // Warehouse / inventory routes
    Route::middleware('jwt')->group(function () {
        // Custom actions first so they aren't shadowed by the {warehouse_item} wildcard.
        Route::get('warehouse-items-low-stock', [WarehouseItemController::class, 'lowStock'])->name('warehouse-items.low-stock');
        Route::post('warehouse-items/{id}/restock', [WarehouseItemController::class, 'restock'])->name('warehouse-items.restock');
        Route::post('warehouse-items/{id}/adjust', [WarehouseItemController::class, 'adjust'])->name('warehouse-items.adjust');
        Route::get('warehouse-items/{id}/transactions', [WarehouseItemController::class, 'transactions'])->name('warehouse-items.transactions');
        Route::apiResource('warehouse-items', WarehouseItemController::class);

        // Default kit (bill of materials) per case category
        Route::get('case-categories/{id}/warehouse-items', [CaseCategoryWarehouseController::class, 'index'])->name('case-categories.warehouse-items.index');
        Route::put('case-categories/{id}/warehouse-items', [CaseCategoryWarehouseController::class, 'sync'])->name('case-categories.warehouse-items.sync');
    });

    // Notification routes
    Route::middleware('jwt')->group(function () {
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread-count');
        Route::get('notifications/push/public-key', [NotificationController::class, 'pushPublicKey'])->name('notifications.push.public-key');
        Route::post('notifications/push/subscribe', [NotificationController::class, 'pushSubscribe'])->name('notifications.push.subscribe');
        Route::post('notifications/push/unsubscribe', [NotificationController::class, 'pushUnsubscribe'])->name('notifications.push.unsubscribe');
        Route::get('notifications/onesignal/external-id', [NotificationController::class, 'oneSignalExternalId'])->name('notifications.onesignal.external-id');
        Route::post('notifications/onesignal/subscribe', [NotificationController::class, 'updatePlayerID'])->name('notifications.onesignal.subscribe');
        Route::post('notifications/onesignal/unsubscribe', [NotificationController::class, 'removePlayerID'])->name('notifications.onesignal.unsubscribe');
        Route::post('notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
        Route::post('notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::delete('notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
    });

    // Note routes
    Route::middleware('jwt')->group(function () {
        Route::get('notes/{noteableType}/{noteableId}', [NoteController::class, 'byNoteable']);
        Route::apiResource('notes', NoteController::class);
    });

    // Image routes
    Route::middleware('jwt')->group(function () {
        // Custom routes must come BEFORE apiResource
        Route::get('images/by-imageable', [ImageController::class, 'getByImageable'])->name('images.by-imageable');
        Route::get('images/statistics/summary', [ImageController::class, 'statistics'])->name('images.statistics');
        Route::patch('images/{id}/order', [ImageController::class, 'updateOrder'])->name('images.update-order');
        
        // Standard CRUD operations
        Route::apiResource('images', ImageController::class);
    });

    // Doctor routes
    Route::middleware('jwt')->group(function () {
        Route::apiResource('doctors', DoctorController::class);
        Route::get('doctors-active', [DoctorController::class, 'active']);
    });

    // Secretary routes
    Route::middleware('jwt')->prefix('secretaries')->group(function () {
        Route::get('/available-permissions', [SecretaryController::class, 'availablePermissions']);
        Route::get('/', [SecretaryController::class, 'index']);
        Route::post('/', [SecretaryController::class, 'store']);
        Route::get('/{secretary}', [SecretaryController::class, 'show']);
        Route::put('/{secretary}', [SecretaryController::class, 'update']);
        Route::delete('/{secretary}', [SecretaryController::class, 'destroy']);
        Route::patch('/{secretary}/permissions', [SecretaryController::class, 'updatePermissions']);
        Route::patch('/{secretary}/toggle-status', [SecretaryController::class, 'toggleStatus']);
    });

    // Orthodontics module (optional, per clinic) - see app/Modules/Orthodontics
    require base_path('app/Modules/Orthodontics/routes.php');

    // 3D Imaging (experimental, per clinic): a patient's CBCT scans
    Route::middleware(['jwt', EnsureTokenMatchesTenant::class, EnsureImagingEnabled::class])
        ->prefix('patients/{patient}/imaging-studies')
        ->whereNumber(['patient', 'study'])
        ->group(function () {
            Route::get('/', [ImagingStudyController::class, 'index']);
            Route::post('/', [ImagingStudyController::class, 'store']);
            Route::post('{study}/files', [ImagingStudyController::class, 'upload']);
            Route::post('{study}/complete', [ImagingStudyController::class, 'complete']);
            Route::post('{study}/launch', [ImagingStudyController::class, 'launch']);
            Route::delete('{study}', [ImagingStudyController::class, 'destroy']);
        });

    // The 3D planner (planner.smartclinic.software). Its own short-lived tokens, each
    // for one scan, instead of 'jwt' - see EnsurePlannerToken
    Route::prefix('planner')->group(function () {
        Route::post('session', [PlannerController::class, 'session'])
            ->middleware([EnsurePlannerToken::class . ':launch', EnsureImagingEnabled::class]);

        Route::middleware([EnsurePlannerToken::class . ':session', EnsureImagingEnabled::class])->group(function () {
            Route::get('study', [PlannerController::class, 'show']);
            Route::get('study/files', [PlannerController::class, 'files']);
            Route::put('study/plan', [PlannerController::class, 'savePlan']);
        });
    });

    // Clinic data export (patients, cases, bills) for Settings → Export data
    Route::get('clinic-export', [ClinicDataExportController::class, 'index']);

    // Activity log: who changed what (clinic owner only, checked in the controller)
    Route::middleware('jwt')->prefix('activity-logs')->group(function () {
        Route::get('/', [ActivityLogController::class, 'index']);
        Route::get('/options', [ActivityLogController::class, 'options']);
    });

    // Clinic settings routes
    Route::middleware('jwt')->prefix('clinic-settings')->group(function () {
        Route::get('/', [ClinicSettingController::class, 'index']);
        Route::get('/display', [ClinicSettingController::class, 'display']);
        Route::get('/{key}', [ClinicSettingController::class, 'show']);
        Route::put('/{key}', [ClinicSettingController::class, 'update']);
        Route::post('/bulk-update', [ClinicSettingController::class, 'updateBulk']);
        Route::post('/upload-logo', [ClinicSettingController::class, 'uploadLogo']);
        Route::delete('/{key}', [ClinicSettingController::class, 'destroy']);
    });

    // ============================================
    // AI CHATBOT ROUTES (JWT required)
    // One chatbot: answers questions and, only after the user confirms,
    // performs actions (bookings, payments...) through this API
    // ============================================
    Route::middleware('jwt')->prefix('ai')->group(function () {
        Route::middleware(EnsureTokenMatchesTenant::class)->group(function () {
            Route::post('chat', [AIAgentController::class, 'message']);
            Route::get('chat/conversations/{conversation}', [AIAgentController::class, 'conversation']);
            Route::get('chat/actions/{action}', [AIAgentController::class, 'showAction']);
            Route::post('chat/actions/{action}/confirm', [AIAgentController::class, 'confirm']);
            Route::post('chat/actions/{action}/cancel', [AIAgentController::class, 'cancel']);
        });
        Route::post('analyze-xray', [AIController::class, 'analyzeXray']);
        Route::post('sync-embeddings', [AIController::class, 'syncEmbeddings']);
        Route::post('sync-medical-knowledge', [AIController::class, 'syncMedicalKnowledge']);
        Route::get('capabilities', [AIController::class, 'getCapabilities']);
    });

    // ============================================
    // MESSAGING & AUTOMATION ROUTES (JWT required)
    // ============================================
    Route::middleware('jwt')->prefix('messaging')->group(function () {
        // Messaging Settings
        Route::get('settings', [MessagingSettingController::class, 'index']);
        Route::post('settings', [MessagingSettingController::class, 'upsert']);
        Route::post('settings/test-connection', [MessagingSettingController::class, 'testConnection']);
        Route::get('settings/webhook-info', [MessagingSettingController::class, 'webhookInfo']);

        // Message Templates
        Route::apiResource('templates', MessageTemplateController::class);
        Route::get('templates/{id}/preview', [MessageTemplateController::class, 'preview']);

        // Automation Rules
        Route::apiResource('automation-rules', AutomationRuleController::class);
        Route::post('automation-rules/{id}/trigger', [AutomationRuleController::class, 'trigger']);

        // Automation Targets
        Route::get('automation-targets', [AutomationTargetController::class, 'index']);
        Route::get('automation-targets/{id}', [AutomationTargetController::class, 'show']);
        Route::post('automation-targets/{id}/cancel', [AutomationTargetController::class, 'cancel']);

        // Conversations
        Route::get('conversations', [ConversationController::class, 'index']);
        Route::get('conversations/{id}', [ConversationController::class, 'show']);
        Route::post('conversations/{id}/send', [ConversationController::class, 'sendMessage']);
    });

    // ============================================
    // REPORTS & ANALYTICS ROUTES (JWT required)
    // ============================================
    Route::middleware('jwt')->prefix('reports')->group(function () {

        // Reports Module: overview (KPIs + clinic summary for the selected period)
        Route::get('overview', [OverviewReportController::class, 'index']);

        // Reports Module: doctors report (list + drill-down)
        Route::prefix('doctors')->group(function () {
            Route::get('/', [DoctorReportController::class, 'index']);
            Route::get('/{doctor}', [DoctorReportController::class, 'show'])->whereNumber('doctor');
        });

        // Reports Module: patient accounts report (list + drill-down)
        Route::prefix('patient-accounts')->group(function () {
            Route::get('/', [PatientAccountReportController::class, 'index']);
            Route::get('/{patient}', [PatientAccountReportController::class, 'show'])->whereNumber('patient');
        });

        // Reports Module: cases grouped by category (list + drill-down)
        Route::prefix('case-categories')->group(function () {
            Route::get('/', [CaseCategoryReportController::class, 'index']);
            Route::get('/{category}', [CaseCategoryReportController::class, 'show'])->whereNumber('category');
        });

        // Reports Module: revenue & payments table
        Route::get('revenue/payments', [RevenueReportController::class, 'payments']);

        // Reports Module: expenses table
        Route::get('expenses/list', [ExpenseReportController::class, 'index']);

        // Reports Module: appointments table
        Route::get('appointments/list', [AppointmentReportController::class, 'index']);

        // Reports Module: outstanding balances table
        Route::get('outstanding-balances', [OutstandingBalanceReportController::class, 'index']);

        // Dashboard Overview
        Route::get('dashboard/overview', [DashboardReportController::class, 'overview']);
        Route::get('dashboard/today', [DashboardReportController::class, 'today']);
        
        // Patient Reports
        Route::prefix('patients')->group(function () {
            Route::get('summary', [PatientReportController::class, 'summary']);
            Route::get('by-source', [PatientReportController::class, 'bySource']);
            Route::get('by-doctor', [PatientReportController::class, 'byDoctor']);
            Route::get('trend', [PatientReportController::class, 'trend']);
            Route::get('age-distribution', [PatientReportController::class, 'ageDistribution']);
        });
        
        // Case Reports
        Route::prefix('cases')->group(function () {
            Route::get('summary', [CaseReportController::class, 'summary']);
            Route::get('by-category', [CaseReportController::class, 'byCategory']);
            Route::get('by-status', [CaseReportController::class, 'byStatus']);
            Route::get('by-doctor', [CaseReportController::class, 'byDoctor']);
            Route::get('trend', [CaseReportController::class, 'trend']);
        });
        
        // Reservation Reports
        Route::prefix('reservations')->group(function () {
            Route::get('summary', [ReservationReportController::class, 'summary']);
            Route::get('by-status', [ReservationReportController::class, 'byStatus']);
            Route::get('by-doctor', [ReservationReportController::class, 'byDoctor']);
            Route::get('trend', [ReservationReportController::class, 'trend']);
        });
        
        // Financial Reports
        Route::prefix('financial')->group(function () {
            // Bills/Revenue
            Route::get('bills/summary', [FinancialReportController::class, 'billsSummary']);
            Route::get('revenue/by-doctor', [FinancialReportController::class, 'revenueByDoctor']);
            Route::get('revenue/trend', [FinancialReportController::class, 'revenueTrend']);
            Route::get('bills/by-payment-status', [FinancialReportController::class, 'billsByPaymentStatus']);
            
            // Expenses
            Route::get('expenses/summary', [FinancialReportController::class, 'expensesSummary']);
            Route::get('expenses/by-category', [FinancialReportController::class, 'expensesByCategory']);
            Route::get('expenses/trend', [FinancialReportController::class, 'expensesTrend']);
            
            // Profit/Loss
            Route::get('profit-loss', [FinancialReportController::class, 'profitLoss']);
            Route::get('profit-loss/trend', [FinancialReportController::class, 'profitLossTrend']);
            
            // Doctor Performance
            Route::get('doctor-performance', [FinancialReportController::class, 'doctorPerformance']);
        });
        
        // Legacy bill report (kept for backward compatibility)
        Route::get('bills', [BillReportController::class, 'index']);
    });
});

// Compatibility for installed Android releases. Older clients post their
// OneSignal subscription ID here, before the tenant API was moved under
// /api/tenant. The tenant is resolved from their JWT's tenant_id claim (or the
// usual X-Tenant-ID header), so this remains isolated to the correct clinic.
Route::middleware([
    'api',
    InitializeTenancyByHeader::class,
    'jwt',
])->prefix('api')->group(function () {
    Route::post('notifications/player-id', [NotificationController::class, 'updatePlayerID'])
        ->name('notifications.legacy-player-id');
});

// ============================================
// TENANT WEB ROUTES (Initialized by Domain/Subdomain)
// For web-based access
// ============================================
Route::middleware([
    'web',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])->group(function () {
    Route::get('/', function () {
        return response()->json([
            'success' => true,
            'message' => 'Welcome to ' . tenant('name'),
            'message_ar' => 'مرحباً بك في ' . tenant('name'),
            'tenant_id' => tenant('id'),
        ]);
    });
});
