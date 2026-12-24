<?php

namespace App\Models;

use App\Traits\RecordsActivity;
use App\Traits\HasEmbeddings;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class Patient extends Model
{
    use HasFactory, SoftDeletes, HasEmbeddings, RecordsActivity;

    /**
     * Activity log: the public profile link token is logged as changed, never its value.
     */
    protected array $activityLogMasked = ['public_token'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'age',
        'doctor_id',
        'phone',
        'phone2',
        'systemic_conditions',
        'sex',
        'address',
        'notes',
        'birth_date',
        'rx_id',
        'note',
        'from_where_come_id',
        'identifier',
        'qr_code',
        'credit_balance',
        'credit_balance_add_at',
        'creator_id',
        'updator_id',
        'tooth_details',
        'public_token',
        'is_public_profile_enabled',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'age' => 'integer',
            'doctor_id' => 'integer',
            'sex' => 'integer',
            'birth_date' => 'date',
            'from_where_come_id' => 'integer',
            'credit_balance' => 'integer',
            'credit_balance_add_at' => 'datetime',
            'creator_id' => 'integer',
            'updator_id' => 'integer',
            'tooth_details' => 'array',
            'is_public_profile_enabled' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Automatically generate public_token when creating
        static::creating(function ($model) {
            if (empty($model->public_token)) {
                $model->public_token = Str::uuid()->toString();
            }
            if ($model->is_public_profile_enabled === null) {
                $model->is_public_profile_enabled = true;
            }
            if (Auth::check()) {
                $model->creator_id = Auth::id();
                $model->updator_id = Auth::id();
            }
        });

        // Automatically set updator_id when updating
        static::updating(function ($model) {
            if (Auth::check()) {
                $model->updator_id = Auth::id();
            }
        });

        // Cascade soft-delete to all of the patient's related records.
        // Only runs for soft deletes (not forceDelete, which cascades via DB constraints/manual cleanup).
        static::deleting(function (Patient $patient) {
            if ($patient->isForceDeleting()) {
                return;
            }

            $patient->cases->each(function (CaseModel $case) {
                $case->bills->each(fn ($bill) => $bill->delete());
                $case->notes()->get()->each(fn ($note) => $note->delete());
                $case->images->each(fn ($image) => $image->delete());
                $case->delete();
            });

            $patient->reservations->each(function (Reservation $reservation) {
                $reservation->bills->each(fn ($bill) => $bill->delete());
                $reservation->notes()->get()->each(fn ($note) => $note->delete());
                $reservation->delete();
            });

            $patient->recipes->each(function (Recipe $recipe) {
                $recipe->recipeItems->each(fn ($item) => $item->delete());
                $recipe->delete();
            });

            $patient->bills->each(fn ($bill) => $bill->delete());
            $patient->bookingRequests->each(fn ($bookingRequest) => $bookingRequest->delete());
            $patient->notes()->get()->each(fn ($note) => $note->delete());
            $patient->images->each(fn ($image) => $image->delete());
        });
    }

    /**
     * Get the doctor assigned to the patient.
     */
    public function doctor()
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /**
     * Get the source where the patient came from.
     */
    public function fromWhereCome()
    {
        return $this->belongsTo(FromWhereCome::class, 'from_where_come_id');
    }

    /**
     * Get the cases for the patient.
     */
    public function cases()
    {
        return $this->hasMany(CaseModel::class);
    }

    /**
     * Get the recipes for the patient.
     */
    public function recipes()
    {
        return $this->hasMany(Recipe::class);
    }

    /**
     * Get all of the patient's notes.
     */
    public function notes()
    {
        return $this->morphMany(Note::class, 'noteable');
    }

    /**
     * Get all of the patient's reservations.
     */
    public function reservations()
    {
        return $this->hasMany(Reservation::class);
    }

    /**
     * Get all of the patient's bills.
     */
    public function bills()
    {
        return $this->hasMany(Bill::class);
    }

    /**
     * Get all of the patient's images.
     */
    public function images()
    {
        return $this->morphMany(Image::class, 'imageable');
    }

    /**
     * The patient's current profile photo, shown on the patient page and list.
     */
    public function profilePhoto()
    {
        return $this->morphOne(Image::class, 'imageable')
            ->ofMany(['id' => 'max'], fn ($query) => $query->where('type', 'profile'));
    }

    /**
     * Get all of the patient's booking requests.
     */
    public function bookingRequests()
    {
        return $this->hasMany(BookingRequest::class);
    }

    /**
     * The patient's age, worked out from the birth date when there is one so it
     * stays current (the stored age is from the day the patient was saved). Patients
     * entered by age, or with a nonsense imported date, fall back to the stored age.
     */
    public function getAgeAttribute($value): ?int
    {
        $age = $this->birth_date ? (int) $this->birth_date->diffInYears(now()) : null;

        if ($age !== null && $age >= 0 && $age <= 150) {
            return $age;
        }

        return $value === null ? null : (int) $value;
    }

    /**
     * Get the patient's gender label.
     */
    public function getSexLabelAttribute(): string
    {
        return match($this->sex) {
            1 => 'Male',
            2 => 'Female',
            default => 'Unknown',
        };
    }

    /**
     * Scope a query to filter by doctor.
     */
    public function scopeByDoctor($query, int $doctorId)
    {
        return $query->where('doctor_id', $doctorId);
    }

    /**
     * Get the user who created this patient.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * Get the user who last updated this patient.
     */
    public function updator()
    {
        return $this->belongsTo(User::class, 'updator_id');
    }

    /**
     * Find a patient by their public token.
     *
     * @param string $token
     * @return Patient|null
     */
    public static function findByPublicToken(string $token): ?Patient
    {
        return static::where('public_token', $token)
            ->where('is_public_profile_enabled', true)
            ->first();
    }

    /**
     * Regenerate the public token.
     *
     * @return string
     */
    public function regeneratePublicToken(): string
    {
        $this->public_token = Str::uuid()->toString();
        $this->save();

        return $this->public_token;
    }

    /**
     * Get the public profile URL.
     *
     * Includes ?clinic={tenant_id} so the API can resolve the tenant
     * without requiring the caller to pass a header.
     *
     * @return string
     */
    public function getPublicProfileUrlAttribute(): string
    {
        $tenantId = tenant('id');
        $base = config('app.url') . '/api/tenant/public/patients/' . $this->public_token;
        return $tenantId ? $base . '?clinic=' . $tenantId : $base;
    }

    /**
     * Scope a query to only include patients with public profile enabled.
     */
    public function scopePublicEnabled($query)
    {
        return $query->where('is_public_profile_enabled', true);
    }

    /**
     * Scope a query to only include patients with unpaid cases.
     *
     * Free cases (price = 0) are treated as paid, so they never make a patient
     * show up as having unpaid cases. Mirrors scopeAllCasesPaid().
     */
    public function scopeHasUnpaidCases($query)
    {
        return $query->whereHas('cases', function ($q) {
            $q->where('price', '!=', 0)
              ->where('is_paid', false);
        });
    }

    /**
     * Scope a query to only include patients with all cases paid.
     */
    public function scopeAllCasesPaid($query)
    {
        return $query->whereDoesntHave('cases', function ($q) {
            $q->where('price', '!=', 0)
              ->where('is_paid', false);
        })->whereHas('cases', function ($q) {
            $q->where('price', '!=', 0);
        });
    }

    /**
     * Convert patient data to embedding content string.
     */
    public function toEmbeddingContent(): string
    {
        $parts = [
            "Patient: {$this->name}",
            $this->phone ? "Phone: {$this->phone}" : null,
            $this->phone2 ? "Phone 2: {$this->phone2}" : null,
            $this->age ? "Age: {$this->age}" : null,
            "Sex: {$this->sex_label}",
            $this->address ? "Address: {$this->address}" : null,
            $this->systemic_conditions ? "Systemic Conditions: {$this->systemic_conditions}" : null,
            $this->note ? "Notes: {$this->note}" : null,
            $this->doctor ? "Doctor: {$this->doctor->name}" : null,
        ];

        return implode('. ', array_filter($parts));
    }
}
