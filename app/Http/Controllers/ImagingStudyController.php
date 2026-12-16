<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsurePlannerToken;
use App\Models\ImagingStudy;
use App\Models\Patient;
use App\Modules\Orthodontics\Cbct\DicomHeaderParser;
use App\Modules\Orthodontics\Services\OrthodonticsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;

/**
 * 3D Imaging (experimental): a patient's CBCT scans.
 *
 * A scan is uploaded in batches (create -> files -> complete) so each request
 * stays within the PHP upload limits, then opened in the 3D planner, which talks
 * to PlannerController. Scans count as images, so the clinic's image permissions
 * apply, together with the permission to see patients.
 */
class ImagingStudyController extends Controller
{
    /** PHP drops files past max_file_uploads (20 by default) without an error. */
    private const MAX_BATCH_FILES = 20;
    private const MAX_FILES = 2000;

    public function __construct()
    {
        $this->middleware('permission:view-clinic-patients');
        $this->middleware('permission:view-images');
        $this->middleware('permission:create-image')->only(['store', 'upload', 'complete']);
        $this->middleware('permission:delete-image')->only(['destroy']);
    }

    public function index(int $patient): JsonResponse
    {
        // Everything but the plan, which can be large and is only for the planner.
        $studies = ImagingStudy::where('patient_id', $this->patient($patient)->id)->latest('id')->get([
            'id', 'name', 'status', 'modality', 'study_date', 'files_count', 'total_size',
            'plan_revision', 'plan_updated_at', 'created_at',
        ]);

        return $this->ok($studies->map(fn (ImagingStudy $study) => $this->present($study)));
    }

    public function store(Request $request, int $patient): JsonResponse
    {
        $data = $request->validate(['name' => ['nullable', 'string', 'max:190']]);

        $study = ImagingStudy::create([
            'patient_id' => $this->patient($patient)->id,
            'name' => $data['name'] ?? null,
            'status' => ImagingStudy::STATUS_UPLOADING,
            'uploaded_by' => Auth::id(),
        ]);

        return $this->ok($this->present($study), 201);
    }

    /**
     * One batch of DICOM files. Sending a file again replaces it, so a batch can
     * be retried after a dropped connection.
     */
    public function upload(Request $request, int $patient, int $study): JsonResponse
    {
        $study = $this->study($patient, $study);
        abort_if($study->status !== ImagingStudy::STATUS_UPLOADING, 409, 'This scan is already complete.');

        $request->validate([
            'files' => ['required', 'array', 'max:' . self::MAX_BATCH_FILES],
            'files.*' => ['required', 'file'],
        ]);
        abort_if(
            count(ImagingStudy::disk()->files($study->directory())) >= self::MAX_FILES,
            422,
            'This scan has too many files.'
        );

        $skipped = [];
        foreach ($request->file('files') as $file) {
            if ($reason = $this->storeFile($study, $file)) {
                $skipped[] = ['file' => $file->getClientOriginalName(), 'reason' => $reason];
            }
        }

        return $this->ok([
            'accepted' => count($request->file('files')) - count($skipped),
            'skipped' => $skipped,
        ]);
    }

    public function complete(int $patient, int $study): JsonResponse
    {
        $study = $this->study($patient, $study);
        $disk = ImagingStudy::disk();
        $files = $disk->files($study->directory());
        abort_if(!$files, 422, 'Upload at least one DICOM file first.');

        $study->update([
            'status' => ImagingStudy::STATUS_READY,
            'files_count' => count($files),
            'total_size' => array_sum(array_map(fn ($path) => $disk->size($path), $files)),
        ]);

        return $this->ok($this->present($study));
    }

    /**
     * A link that opens this scan in the planner: single use, valid for a minute.
     * The token is in the fragment, which browsers never send to a server.
     */
    public function launch(int $patient, int $study): JsonResponse
    {
        $study = $this->study($patient, $study);
        abort_if($study->status !== ImagingStudy::STATUS_READY, 409, 'This scan is not fully uploaded.');

        $token = EnsurePlannerToken::issue(Auth::user(), $study, EnsurePlannerToken::LAUNCH);

        return $this->ok(['url' => rtrim((string) config('services.planner.url'), '/') . '/#token=' . $token]);
    }

    public function destroy(int $patient, int $study): JsonResponse
    {
        $study = $this->study($patient, $study);

        // An unfinished upload is thrown away; a complete scan is a medical record,
        // so its files and plan are kept and only hidden.
        if ($study->status === ImagingStudy::STATUS_UPLOADING) {
            ImagingStudy::disk()->deleteDirectory($study->directory());
        }
        $study->delete();

        return $this->ok(null);
    }

    /**
     * Store one file, or return why it was skipped.
     */
    private function storeFile(ImagingStudy $study, UploadedFile $file): ?string
    {
        try {
            $header = DicomHeaderParser::parseFile($file->getRealPath());
        } catch (OrthodonticsException $e) {
            return $e->getMessage();
        }

        if (empty($header['rows']) || empty($header['columns'])) {
            return 'Not an image.';
        }
        if ($header['frames'] > 1) {
            // The planner reads one slice per file.
            return 'Multi-frame DICOM is not supported. Export the scan as single slices.';
        }
        // Another study in the same folder may be another patient's.
        if ($study->study_instance_uid && $study->study_instance_uid !== $header['study_instance_uid']) {
            return 'Belongs to a different scan.';
        }

        // Named after the slice's UID, hashed because it comes from the file.
        $stored = ImagingStudy::disk()->putFileAs($study->directory(), $file, sha1($header['sop_instance_uid']) . '.dcm');
        abort_if(!$stored, 500, 'The scan could not be stored.');

        if (!$study->study_instance_uid) {
            $date = $header['study_date'] ?? '';
            $study->update([
                'study_instance_uid' => $header['study_instance_uid'],
                'modality' => mb_substr($header['modality'] ?? '', 0, 16) ?: null,
                'study_date' => preg_match('/^(\d{4})(\d{2})(\d{2})$/', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                    ? "$m[1]-$m[2]-$m[3]"
                    : null,
            ]);
        }

        return null;
    }

    private function patient(int $id): Patient
    {
        return Patient::find($id) ?? abort(404, 'Patient not found');
    }

    /** Always looked up through the patient, so another patient's scan is not found. */
    private function study(int $patientId, int $id): ImagingStudy
    {
        return ImagingStudy::where('patient_id', $this->patient($patientId)->id)->find($id) ?? abort(404, 'Scan not found');
    }

    private function present(ImagingStudy $study): array
    {
        return [
            'id' => $study->id,
            'name' => $study->name,
            'status' => $study->status,
            'modality' => $study->modality,
            'study_date' => $study->study_date?->format('Y-m-d'),
            'files_count' => $study->files_count,
            'total_size' => $study->total_size,
            'has_plan' => $study->plan_revision > 0,
            'plan_updated_at' => $study->plan_updated_at?->toIso8601String(),
            'created_at' => $study->created_at?->toIso8601String(),
        ];
    }

    private function ok($data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }
}
