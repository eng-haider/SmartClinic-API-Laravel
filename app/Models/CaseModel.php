<?php
namespace App\Models;
use App\Traits\RecordsActivity;
use App\Events\CaseCreated;
use App\Events\CaseCompleted;
use App\Services\ReservationAutoComplete;
use App\Traits\HasEmbeddings;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class CaseModel extends Model
{
    use HasFactory, SoftDeletes, HasEmbeddings, RecordsActivity;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'cases';

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        // Dispatch events AFTER the HTTP response is sent so automation
        // rule lookups + target inserts don't block the POST/PATCH.
        static::created(function (CaseModel $case) {
            app()->terminating(function () use ($case) {
                CaseCreated::dispatch($case);
            });

            // The patient has been seen: close today's reservation (when the clinic wants it)
            ReservationAutoComplete::forPatient($case->patient_id, $case->doctor_id);
        });

        static::updated(function (CaseModel $case) {
            // wasChanged() must be evaluated here — model state is reset later.
            if ($case->wasChanged('status_id') && $case->status_id === self::COMPLETED_STATUS_ID) {
                app()->terminating(function () use ($case) {
                    CaseCompleted::dispatch($case);
                });
            }
        });
    }

    /**
     * Status ID that represents "completed". Override via clinic settings if needed.
     */
    public const COMPLETED_STATUS_ID = 3;

    /**
     * billable_type values a case's bills are stored under: new bills use the
     * morph class (App\Models\Case), migrated ones the real class name.
     */
    public const BILLABLE_TYPES = ['Case', 'CaseModel', 'App\\Models\\Case', 'App\\Models\\CaseModel'];

    /**
     * Subquery of the ids of the cases whose category is in a department, for
     * whereIn() on a column that points at a case (e.g. bills.billable_id).
     */
    public static function idsInDepartment(int $departmentId): QueryBuilder
    {
        return DB::table('cases')
            ->select('id')
            ->whereIn('case_categores_id', CaseCategory::idsInDepartment($departmentId));
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'patient_id',
        'doctor_id',
        'case_categores_id',
        'notes',
        'status_id',
        'price',
        'tooth_num',
        'root_stuffing',
        'is_paid',
        'case_date',
        'item_cost',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'patient_id' => 'integer',
            'doctor_id' => 'integer',
            'case_categores_id' => 'integer',
            'status_id' => 'integer',
            'price' => 'integer',
            'item_cost' => 'integer',
            'is_paid' => 'boolean',
            'case_date' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Get the patient that owns the case.
     */
    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    /**
     * Get the doctor that owns the case.
     */
    public function doctor()
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /**
     * Get the category of the case.
     */
    public function category()
    {
        return $this->belongsTo(CaseCategory::class, 'case_categores_id');
    }

    /**
     * Get the status of the case.
     */
    public function status()
    {
        return $this->belongsTo(Status::class);
    }

    /**
     * Get all of the case's notes.
     */
    public function notes()
    {
        return $this->morphMany(Note::class, 'noteable');
    }

    /**
     * Get all of the case's bills. Not morphMany(): that only matches getMorphClass()
     * ('App\Models\Case'), so it missed the payments migrated from the old system,
     * which are stored as 'App\Models\CaseModel'.
     */
    public function bills()
    {
        return $this->hasMany(Bill::class, 'billable_id')->whereIn('billable_type', self::BILLABLE_TYPES);
    }

    /**
     * Warehouse items consumed in this case (with consumed quantity + cost snapshot).
     */
    public function warehouseItems()
    {
        return $this->belongsToMany(WarehouseItem::class, 'case_warehouse_item', 'case_id', 'warehouse_item_id')
            ->withPivot(['quantity', 'unit_cost'])
            ->withTimestamps();
    }

    /**
     * Get the ophthalmology encounter details for the case (collection, for API include).
     */
    public function ophthalmologyEncounterDetails()
    {
        return $this->hasMany(OphthalmologyEncounterDetail::class, 'case_id');
    }

    /**
     * Get the single ophthalmology encounter detail for the case (for resource output).
     */
    public function ophthalmologyDetails()
    {
        return $this->hasOne(OphthalmologyEncounterDetail::class, 'case_id');
    }

    /**
     * Get the class name for polymorphic relations.
     * This ensures compatibility with legacy data stored as 'App\Models\Case'
     */
    public function getMorphClass()
    {
        return 'App\Models\Case';
    }

    /**
     * Mark the case paid once its bills cover the price, unpaid otherwise.
     * Runs whenever one of its bills is added, changed or removed.
     */
    public function syncIsPaid(): void
    {
        $paid = (int) $this->bills()->sum('price');

        $this->updateQuietly(['is_paid' => $paid >= (int) $this->price]);
    }

    /**
     * Scope a query to only include paid cases.
     */
    public function scopePaid($query)
    {
        return $query->where('is_paid', true);
    }

    /**
     * Scope a query to only include unpaid cases.
     */
    public function scopeUnpaid($query)
    {
        return $query->where('is_paid', false);
    }

    /**
     * Scope a query to filter by status.
     */
    public function scopeByStatus($query, $statusId)
    {
        return $query->where('status_id', $statusId);
    }

    /**
     * Scope a query to filter by doctor.
     */
    public function scopeByDoctor($query, $doctorId)
    {
        return $query->where('doctor_id', $doctorId);
    }

    /**
     * Scope a query to filter by patient.
     */
    public function scopeByPatient($query, $patientId)
    {
        return $query->where('patient_id', $patientId);
    }

    /**
     * Get all of the case's images.
     */
    public function images()
    {
        return $this->morphMany(Image::class, 'imageable');
    }

    /**
     * The case's notes as they are stored. notes() keys on getMorphClass() ('App\Models\Case'),
     * but NoteRequest saves case notes as 'App\Models\CaseModel', so notes() misses them.
     * Same rows as GET notes/case/{id}.
     */
    public function caseNotes()
    {
        return $this->hasMany(Note::class, 'noteable_id')->where('noteable_type', self::class);
    }

    /**
     * Images uploaded for the case. The app saves them with the short type 'Case'
     * (ImageRequest), which images() does not match either.
     * Same rows as GET images/by-imageable?imageable_type=Case.
     */
    public function caseImages()
    {
        return $this->hasMany(Image::class, 'imageable_id')->where('imageable_type', 'Case');
    }

    /**
     * Convert case data to embedding content string.
     */
    public function toEmbeddingContent(): string
    {
        $parts = [
            "Dental/Medical Case",
            $this->patient ? "Patient: {$this->patient->name}" : null,
            $this->doctor ? "Doctor: {$this->doctor->name}" : null,
            $this->category ? "Category: {$this->category->name}" : null,
            $this->tooth_num ? "Tooth Number: {$this->tooth_num}" : null,
            $this->price ? "Price: {$this->price}" : null,
            $this->status ? "Status: {$this->status->name}" : null,
            "Paid: " . ($this->is_paid ? 'Yes' : 'No'),
            $this->case_date ? "Case Date: {$this->case_date->format('Y-m-d')}" : null,
            $this->getAttribute('notes') ? "Notes: {$this->getAttribute('notes')}" : null,
            $this->root_stuffing ? "Root Stuffing: {$this->root_stuffing}" : null,
        ];

        return implode('. ', array_filter($parts));
    }
}
