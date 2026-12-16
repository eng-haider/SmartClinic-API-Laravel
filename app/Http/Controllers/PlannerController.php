<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsurePlannerToken;
use App\Models\ImagingStudy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * What the 3D planner (planner.smartclinic.software) may do: exchange its launch
 * link for a session, read the one scan the link was made for, and save its plan.
 * The scan comes from the token - see EnsurePlannerToken.
 */
class PlannerController extends Controller
{
    /** Scan bytes per download request, so a dropped connection costs one part. */
    private const PART_BYTES = 32 * 1024 * 1024;
    private const MAX_PLAN_BYTES = 5 * 1024 * 1024;

    public function __construct()
    {
        $this->middleware('permission:view-clinic-patients');
        $this->middleware('permission:view-images');
        $this->middleware('permission:edit-image')->only(['savePlan']);
    }

    /**
     * Exchange the launch token for a session token, once.
     */
    public function session(Request $request): JsonResponse
    {
        // add() is atomic: of two requests with the same link, one gets in.
        // Cache::store() because the tenant's cache facade needs tags, which the
        // database store doesn't have.
        $launch = 'planner-launch:' . JWTAuth::getPayload()->get('jti');
        if (!Cache::store()->add($launch, 1, 300)) {
            return response()->json([
                'success' => false,
                'message' => 'This planner link was already used. Open the scan again from Smart Clinic.',
                'message_ar' => 'استُخدم رابط المخطط من قبل. افتح الأشعة من جديد من Smart Clinic.',
                'code' => 'planner_link_used',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'data' => ['token' => EnsurePlannerToken::issue(Auth::user(), $this->study($request), EnsurePlannerToken::SESSION)],
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        $study = $this->study($request);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $study->id,
                'name' => $study->name,
                'study_instance_uid' => $study->study_instance_uid,
                'study_date' => $study->study_date?->format('Y-m-d'),
                'files_count' => $study->files_count,
                'patient' => ['id' => $study->patient->id, 'name' => $study->patient->name],
                'plan' => $study->plan,
                'plan_revision' => $study->plan_revision,
                'can_edit' => (bool) Auth::user()->checkPermissionTo('edit-image'),
            ],
        ]);
    }

    /**
     * The DICOM files from ?offset= on, up to PART_BYTES, as one multipart/form-data
     * body (browsers read it with Response.formData()). One request per slice would
     * open hundreds of MySQL connections per scan; Hostinger refuses past 20 a second.
     */
    public function files(Request $request): StreamedResponse
    {
        $offset = max(0, (int) $request->query('offset'));
        $disk = ImagingStudy::disk();

        $part = [];
        $bytes = 0;
        foreach (array_slice($disk->files($this->study($request)->directory()), $offset) as $path) {
            $bytes += $disk->size($path);
            if ($part && $bytes > self::PART_BYTES) {
                break;
            }
            $part[] = $path;
        }
        abort_if(!$part, 404, 'No more files.');

        $boundary = 'scan-' . Str::random(40);

        return response()->stream(function () use ($disk, $part, $boundary) {
            foreach ($part as $path) {
                echo "--$boundary\r\n"
                    . 'Content-Disposition: form-data; name="files"; filename="' . basename($path) . "\"\r\n"
                    . "Content-Type: application/dicom\r\n\r\n";
                $stream = $disk->readStream($path);
                fpassthru($stream);
                fclose($stream);
                echo "\r\n";
            }
            echo "--$boundary--\r\n";
        }, 200, [
            'Content-Type' => "multipart/form-data; boundary=$boundary",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Save the plan. `revision` is the one it was based on: a plan saved in the
     * meantime from another window is never overwritten silently.
     */
    public function savePlan(Request $request): JsonResponse
    {
        $study = $this->study($request);
        $data = $request->validate([
            'plan' => ['required', 'array'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);

        // The planner can open other files from the computer; a plan made on one
        // of those has another scan's coordinates.
        if (($data['plan']['studyInstanceUID'] ?? null) !== $study->study_instance_uid) {
            return response()->json([
                'success' => false,
                'message' => 'This plan belongs to a different scan.',
                'message_ar' => 'هذه الخطة تخص أشعة أخرى.',
                'code' => 'plan_scan_mismatch',
            ], 422);
        }

        abort_if(strlen($request->getContent()) > self::MAX_PLAN_BYTES, 422, 'The plan is too large.');

        $saved = DB::transaction(function () use ($request, $study, $data) {
            $current = ImagingStudy::lockForUpdate()->find($study->id);
            if ($current?->plan_revision !== (int) $data['revision']) {
                return null;
            }

            // From the raw body: the request's input has had its strings trimmed and
            // its empty ones turned into null.
            $current->plan = json_decode($request->getContent())->plan;
            $current->plan_revision++;
            $current->plan_updated_at = now();
            $current->plan_updated_by = Auth::id();
            $current->save();

            return $current;
        });

        if (!$saved) {
            return response()->json([
                'success' => false,
                'message' => 'The plan was changed in another window. Reload to see the latest one.',
                'message_ar' => 'تم تعديل الخطة من نافذة أخرى. أعد التحميل لرؤية آخر نسخة.',
                'code' => 'revision_conflict',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'data' => ['plan_revision' => $saved->plan_revision],
        ]);
    }

    private function study(Request $request): ImagingStudy
    {
        return $request->attributes->get('imaging_study');
    }
}
