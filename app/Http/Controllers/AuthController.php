<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Repositories\ImageRepository;
use App\Services\AccountDeletionService;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    /** What the register page shows, never the exception itself: [Arabic, English] */
    private const REGISTER_ERRORS = [
        'phone_taken' => ['رقم الهاتف مسجل مسبقاً.', 'Phone number is already registered.'],
        'email_taken' => ['البريد الإلكتروني مسجل مسبقاً.', 'Email is already registered.'],
        'no_slots'    => ['التسجيل غير متاح حالياً، يرجى التواصل مع الدعم.', 'Registration is not available right now. Please contact support.'],
        'failed'      => ['تعذر إنشاء الحساب، يرجى المحاولة مرة أخرى أو التواصل مع الدعم.', 'The account could not be created. Please try again or contact support.'],
    ];

    /**
     * Create a new controller instance
     */
    public function __construct(private AuthService $authService)
    {
    }

    /**
     * Register a new user
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->register($request->validated());

            $user = $result['user'];
            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => [
                    'user' => [
                        'id'          => $user->id,
                        'name'        => $user->name,
                        'email'       => $user->email,
                        'phone'       => $user->phone,
                        'roles'       => $result['roles'],
                        'permissions' => $result['permissions'],
                        'is_active'   => $user->is_active,
                        'created_at'  => $user->created_at?->format('Y-m-d H:i:s'),
                        'updated_at'  => $user->updated_at?->format('Y-m-d H:i:s'),
                    ],
                    'token'       => $result['token'],
                    'tenant_id'   => $result['tenant_id'],
                    'clinic_name' => $result['clinic_name'],
                    'has_ai_bot'  => $result['has_ai_bot'],
                    'can_merge_patients' => $result['can_merge_patients'] ?? false,
                    'specialty'   => $result['specialty'],
                    'clinic' => [
                        'id'        => $result['tenant_id'],
                        'name'      => $result['clinic_name'],
                        'specialty' => $result['specialty'],
                        'has_ai_bot' => $result['has_ai_bot'],
                        'can_merge_patients' => $result['can_merge_patients'] ?? false,
                    ],
                ],
            ], 201);
        } catch (\DomainException $e) {
            return $this->registerError($request, $e->getMessage(), 422);
        } catch (\Throwable $e) {
            report($e);

            return $this->registerError($request, 'failed', 500);
        }
    }

    private function registerError(Request $request, string $key, int $status): JsonResponse
    {
        [$ar, $en] = self::REGISTER_ERRORS[$key] ?? self::REGISTER_ERRORS['failed'];
        $english = str_starts_with(strtolower((string) $request->header('Accept-Language', 'ar')), 'en');

        return response()->json([
            'success' => false,
            'message' => $english ? $en : $ar,
            'message_ar' => $ar,
        ], $status);
    }

    /**
     * Step 1: Check credentials and return tenant_id
     * POST /api/auth/check-credentials
     */
    public function checkCredentials(LoginRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->checkCredentials(
                $request->validated('phone'),
                $request->validated('password')
            );

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'message_ar' => 'تم التحقق من بيانات الدخول. يرجى المتابعة.',
                'data' => [
                    'tenant_id' => $result['tenant_id'],
                    'clinic_name' => $result['clinic_name'],
                    'user_name' => $result['user_name'],
                    'has_ai_bot' => $result['has_ai_bot'],
                    'can_merge_patients' => $result['can_merge_patients'] ?? false,
                    'specialty' => $result['specialty'],
                    'clinic' => [
                        'id' => $result['tenant_id'],
                        'name' => $result['clinic_name'],
                        'has_ai_bot' => $result['has_ai_bot'],
                        'can_merge_patients' => $result['can_merge_patients'] ?? false,
                        'specialty' => $result['specialty'],
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'message_ar' => 'بيانات الدخول غير صحيحة',
            ], 401);
        }
    }

    /**
     * Step 2: Login user with tenant context
     * POST /api/tenant/auth/login (requires X-Tenant-ID header)
     */
    public function login(LoginRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->login(
                $request->validated('phone'),
                $request->validated('password')
            );

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => [
                    'user' => new UserResource($result['user']),
                    'token' => $result['token'],
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    /**
     * Smart Login: One-step authentication
     * Automatically discovers tenant and logs in
     * POST /api/auth/smart-login
     */
    public function smartLogin(LoginRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->smartLogin(
                $request->validated('phone'),
                $request->validated('password')
            );

            $user = $result['user'];
            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'message_ar' => 'تم تسجيل الدخول بنجاح',
                'data' => [
                    'user' => [
                        'id'          => $user->id,
                        'name'        => $user->name,
                        'email'       => $user->email,
                        'phone'       => $user->phone,
                        'roles'       => $result['roles'],
                        'permissions' => $result['permissions'],
                        'is_active'   => $user->is_active,
                        'created_at'  => $user->created_at?->format('Y-m-d H:i:s'),
                        'updated_at'  => $user->updated_at?->format('Y-m-d H:i:s'),
                    ],
                    'token'       => $result['token'],
                    'tenant_id'   => $result['tenant_id'],
                    'clinic_name' => $result['clinic_name'],
                    'has_ai_bot'  => $result['has_ai_bot'],
                    'can_merge_patients' => $result['can_merge_patients'] ?? false,
                    'specialty'   => $result['specialty'],
                    'clinic' => [
                        'id'       => $result['tenant_id'],
                        'name'     => $result['clinic_name'],
                        'has_ai_bot' => $result['has_ai_bot'],
                        'can_merge_patients' => $result['can_merge_patients'] ?? false,
                        'specialty'  => $result['specialty'],
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'message_ar' => 'فشل تسجيل الدخول: بيانات الدخول غير صحيحة',
            ], 401);
        }
    }

    /**
     * Get authenticated user
     */
    public function me(): JsonResponse
    {
        try {
            $user = $this->authService->me();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found',
                ], 404);
            }

            $user->load('profilePhoto');

            return response()->json([
                'success' => true,
                'message' => 'User retrieved successfully',
                'data' => new UserResource($user),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    /**
     * Logout user
     */
    public function logout(): JsonResponse
    {
        try {
            $result = $this->authService->logout();

            return response()->json([
                'success' => true,
                'message' => $result['message'],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    /**
     * Refresh JWT token
     */
    public function refresh(): JsonResponse
    {
        try {
            $result = $this->authService->refreshToken();

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => [
                    'token' => $result['token'],
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    /**
     * Change password
     */
    public function changePassword(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'current_password' => 'required|string|min:8',
                'new_password' => 'required|string|min:8|confirmed',
            ]);

            $user = $this->authService->me();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated',
                ], 401);
            }

            $result = $this->authService->changePassword(
                $user->id,
                $validated['current_password'],
                $validated['new_password']
            );

            return response()->json([
                'success' => true,
                'message' => $result['message'],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Set the authenticated user's profile photo, replacing the previous one.
     * Only ever touches the caller's own account.
     */
    public function uploadProfilePhoto(Request $request, ImageRepository $images): JsonResponse
    {
        $request->validate([
            'photo' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        $user = $this->authService->me();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated',
            ], 401);
        }

        $user->images()->where('type', 'profile')->get()->each->delete();
        $images->uploadImage($request->file('photo'), 'User', $user->id, 'profile');
        $user->load('profilePhoto');

        return response()->json([
            'success' => true,
            'message' => 'Profile photo updated',
            'data' => new UserResource($user),
        ]);
    }

    /**
     * Remove the authenticated user's profile photo.
     */
    public function deleteProfilePhoto(): JsonResponse
    {
        $user = $this->authService->me();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated',
            ], 401);
        }

        $user->images()->where('type', 'profile')->get()->each->delete();
        $user->load('profilePhoto');

        return response()->json([
            'success' => true,
            'message' => 'Profile photo removed',
            'data' => new UserResource($user),
        ]);
    }

    /**
     * Delete the authenticated user's account (App Store / Google Play
     * requirement). Login is refused immediately; the data is purged after
     * AccountDeletionService::GRACE_DAYS.
     * POST /api/tenant/auth/delete-account
     */
    public function deleteAccount(Request $request, AccountDeletionService $deletions): JsonResponse
    {
        $validated = $request->validate([
            'password' => 'required|string',
        ]);

        $user = $this->authService->me();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated',
            ], 401);
        }

        try {
            $deletion = $deletions->request(
                $user,
                $validated['password'],
                function_exists('tenant') && tenant() ? (string) tenant('id') : null
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'message_ar' => 'كلمة المرور غير صحيحة',
            ], 422);
        }

        try {
            JWTAuth::invalidate(JWTAuth::getToken());
        } catch (\Exception $e) {
            // The account is already inactive, so the token can no longer log in.
        }

        return response()->json([
            'success' => true,
            'message' => 'Account deactivated and scheduled for permanent deletion.',
            'message_ar' => 'تم إيقاف الحساب وسيُحذف نهائياً.',
            'data' => [
                'purge_after' => $deletion->purge_after->toIso8601String(),
                'deletes_clinic' => $deletion->deletes_clinic,
            ],
        ]);
    }
}
