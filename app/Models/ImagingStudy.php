<?php

namespace App\Models;

use App\Traits\RecordsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * A CBCT scan (one DICOM study) of a patient, and the implant plan made on it.
 */
class ImagingStudy extends Model
{
    use RecordsActivity, SoftDeletes;

    public const STATUS_UPLOADING = 'uploading';
    public const STATUS_READY = 'ready';

    /** Activity log: a saved plan is logged as changed, without its whole JSON. */
    protected array $activityLogMasked = ['plan'];
    protected array $activityLogIgnore = ['plan_revision', 'plan_updated_at', 'plan_updated_by'];

    protected $fillable = [
        'patient_id',
        'name',
        'status',
        'study_instance_uid',
        'modality',
        'study_date',
        'files_count',
        'total_size',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'study_date' => 'date:Y-m-d',
            'files_count' => 'integer',
            'total_size' => 'integer',
            'plan' => 'object', // an empty {} in the plan stays {}, not []
            'plan_revision' => 'integer',
            'plan_updated_at' => 'datetime',
        ];
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    /**
     * The clinic's private disk: storage/tenant{id}/app, outside the app/public
     * folder that the /file/tenant route serves. No URL leads to these files.
     */
    public static function disk()
    {
        return Storage::disk('local');
    }

    public function directory(): string
    {
        return 'imaging/study-' . $this->id;
    }
}
