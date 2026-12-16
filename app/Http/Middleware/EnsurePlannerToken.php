<?php

namespace App\Http\Middleware;

use App\Models\ImagingStudy;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Signs in the 3D planner (planner.smartclinic.software).
 *
 * The planner never gets the user's own token, which is valid for years and for
 * the whole API. It gets JWTs of the same kind that carry a `planner` claim and
 * one scan's id, and work on the planner routes only (JwtMiddleware refuses them
 * everywhere else):
 *  - launch:  in the link that opens the planner. Valid for a minute, and only to
 *             be exchanged once for a session (PlannerController::session()).
 *  - session: read that one scan and save its plan, for a working day.
 *
 * The scan comes from the token, never from the request, so there is no id a
 * client could change to reach another scan. The permission middleware after this
 * one re-checks the user's permissions on every request.
 */
class EnsurePlannerToken
{
    public const LAUNCH = 'launch';
    public const SESSION = 'session';

    private const MINUTES = [self::LAUNCH => 1, self::SESSION => 8 * 60];

    public static function issue(User $user, ImagingStudy $study, string $use): string
    {
        $token = JWTAuth::claims([
            'tenant_id' => tenant('id'),
            'planner' => $use,
            'study' => $study->id,
            'exp' => now()->addMinutes(self::MINUTES[$use])->timestamp,
        ])->fromUser($user);

        // jwt-auth keeps the claims for the next token it makes: that one must not
        // become a planner token too.
        JWTAuth::claims([])->factory()->emptyClaims();

        return $token;
    }

    public function handle(Request $request, Closure $next, string $use): Response
    {
        try {
            $payload = JWTAuth::parseToken()->getPayload();
            $user = JWTAuth::authenticate();
        } catch (JWTException) {
            return $this->refuse();
        }

        if ($payload->get('planner') !== $use
            || (string) $payload->get('tenant_id') !== (string) tenant('id')
            || !$user || $user->is_active === false) {
            return $this->refuse();
        }

        $study = ImagingStudy::where('status', ImagingStudy::STATUS_READY)
            ->whereHas('patient')
            ->with('patient')
            ->find($payload->get('study'));

        if (!$study) {
            return response()->json([
                'success' => false,
                'message' => 'Scan not found.',
                'message_ar' => 'الأشعة غير موجودة.',
                'code' => 'scan_not_found',
            ], 404);
        }

        $request->attributes->set('imaging_study', $study);

        return $next($request);
    }

    private function refuse(): Response
    {
        return response()->json([
            'success' => false,
            'message' => 'This planner link has expired. Open the scan again from Smart Clinic.',
            'message_ar' => 'انتهت صلاحية رابط المخطط. افتح الأشعة من جديد من Smart Clinic.',
            'code' => 'planner_link_expired',
        ], 401);
    }
}
