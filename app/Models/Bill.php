<?php

namespace App\Models;

use App\Traits\RecordsActivity;
use App\Traits\HasEmbeddings;
use App\Services\ReservationAutoComplete;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Bill extends Model
{
    use HasFactory, SoftDeletes, HasEmbeddings, RecordsActivity;

    /**
     * The "booted" method of the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Set creator_id when creating
        static::creating(function ($bill) {
            if (auth()->check() && is_null($bill->creator_id)) {
                $bill->creator_id = auth()->id();
            }
        });

        // The patient has paid: close today's reservation (when the clinic wants it)
        static::created(function ($bill) {
            ReservationAutoComplete::forPatient($bill->patient_id, $bill->doctor_id);
        });

        // Set updator_id when updating
        static::updating(function ($bill) {
            if (auth()->check()) {
                $bill->updator_id = auth()->id();
            }
        });

        // Sync is_paid on ClinicExpense when a bill instalment is added or removed
        $syncExpense = function ($bill) {
            if ($bill->billable_type === \App\Models\ClinicExpense::class && $bill->billable_id) {
                $expense = \App\Models\ClinicExpense::find($bill->billable_id);
                $expense?->syncIsPaid();
            }
        };

        static::saved($syncExpense);
        static::deleted($syncExpense);

        // Sync is_paid on the case the same way, so paying in instalments marks it
        // paid once the bills cover its price. A bill moved to another case also
        // re-checks the case it left.
        $syncCase = function ($bill) {
            if (!in_array($bill->billable_type, CaseModel::BILLABLE_TYPES, true)) {
                return;
            }

            $caseIds = array_filter([
                $bill->billable_id,
                $bill->wasChanged('billable_id') ? $bill->getOriginal('billable_id') : null,
            ]);

            CaseModel::whereIn('id', $caseIds)->get()->each->syncIsPaid();
        };

        static::saved($syncCase);
        static::deleted($syncCase);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'patient_id',
        'billable_id',
        'billable_type',
        'price',
        'doctor_id',
        'creator_id',
        'updator_id',
        'use_credit',
        'bill_date',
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
            'billable_id' => 'integer',
            'doctor_id' => 'integer',
            'creator_id' => 'integer',
            'updator_id' => 'integer',
            'price' => 'integer',
            'use_credit' => 'boolean',
            'bill_date' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Get the parent billable model (Case, Reservation, etc.).
     */
    public function billable()
    {
        return $this->morphTo()->morphWith([
            \App\Models\CaseModel::class    => ['patient', 'doctor', 'category', 'status'],
            \App\Models\ClinicExpense::class => ['category', 'doctor'],
        ]);
    }

    /**
     * Get the patient that owns the bill.
     */
    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    /**
     * Get the doctor assigned to the bill.
     */
    public function doctor()
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /**
     * Get the user who created the bill.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * Get the user who last updated the bill.
     */
    public function updator()
    {
        return $this->belongsTo(User::class, 'updator_id');
    }

    /**
     * Get all of the bill's notes.
     */
    public function notes()
    {
        return $this->morphMany(Note::class, 'noteable');
    }

    /**
     * Scope a query to only include paid bills.
     * Bills are always considered paid, so this returns all bills.
     */
    public function scopePaid($query)
    {
        return $query;
    }

    /**
     * Scope a query to only include unpaid bills.
     * Bills are always paid, so this returns nothing.
     */
    public function scopeUnpaid($query)
    {
        return $query->whereRaw('1 = 0');
    }

    /**
     * Scope a query to only include bills that used credit.
     */
    public function scopeUsingCredit($query)
    {
        return $query->where('use_credit', true);
    }

    /**
     * Scope a query to only include bills that didn't use credit.
     */
    public function scopeNotUsingCredit($query)
    {
        return $query->where('use_credit', false);
    }

    /**
     * Scope a query to filter by patient.
     */
    public function scopeByPatient($query, int $patientId)
    {
        return $query->where('patient_id', $patientId);
    }

    /**
     * Scope a query to filter bills from a specific date.
     */
    public function scopeDateFrom($query, $date)
    {
        return $query->where('created_at', '>=', $date);
    }

    /**
     * Scope a query to filter bills until a specific date.
     */
    public function scopeDateTo($query, $date)
    {
        return $query->where('created_at', '<=', $date);
    }

    /**
     * Scope a query to filter by doctor.
     */
    public function scopeByDoctor($query, int $doctorId)
    {
        return $query->where('doctor_id', $doctorId);
    }

    /**
     * Scope a query to filter by billable type.
     */
    public function scopeByBillableType($query, string $type)
    {
        return $query->where('billable_type', $type);
    }

    /**
     * Scope a query to filter by date range.
     */
    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('created_at', [$startDate, $endDate]);
    }

    /**
     * Scope a query to get total revenue.
     */
    public function scopeTotalRevenue($query)
    {
        return $query->paid()->sum('price');
    }

    /**
     * Scope a query to get total outstanding.
     */
    public function scopeTotalOutstanding($query)
    {
        return $query->unpaid()->sum('price');
    }

    /**
     * Mark bill as paid (no-op: bills are always paid).
     */
    public function markAsPaid(): bool
    {
        return true;
    }

    /**
     * Mark bill as unpaid (no-op: bills are always paid).
     */
    public function markAsUnpaid(): bool
    {
        return true;
    }

    /**
     * Get payment status label.
     * Bills are always considered paid.
     */
    public function getPaymentStatusAttribute(): string
    {
        return 'Paid';
    }

    /**
     * Get credit usage label.
     */
    public function getCreditUsageAttribute(): string
    {
        return $this->use_credit ? 'Credit Used' : 'No Credit';
    }

    /**
     * Convert bill data to embedding content string.
     */
    public function toEmbeddingContent(): string
    {
        // Map billable type to human-readable name
        $billableType = match ($this->billable_type) {
            'App\Models\Case', 'App\Models\CaseModel' => 'Case',
            'App\Models\Reservation' => 'Reservation',
            default => $this->billable_type ?? 'Unknown',
        };

        $parts = [
            "Payment Received (from auditor)",
            $this->patient ? "Patient: {$this->patient->name}" : null,
            $this->doctor ? "Doctor: {$this->doctor->name}" : null,
            "Price: {$this->price}",
            "Billable Type: {$billableType}",
            $this->bill_date ? "Bill Date: {$this->bill_date->format('Y-m-d')}" : null,
            $this->use_credit ? "Credit Used: Yes" : null,
        ];

        return implode('. ', array_filter($parts));
    }
}
