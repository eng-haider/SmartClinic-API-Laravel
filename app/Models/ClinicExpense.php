<?php

namespace App\Models;

use App\Traits\RecordsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClinicExpense extends Model
{
    use HasFactory, SoftDeletes, RecordsActivity;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'clinic_expenses';

    /**
     * The "booted" method of the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Set creator_id when creating
        static::creating(function ($model) {
            if (auth()->check() && is_null($model->creator_id)) {
                $model->creator_id = auth()->id();
            }
        });

        // Set updator_id when updating
        static::updating(function ($model) {
            if (auth()->check()) {
                $model->updator_id = auth()->id();
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'quantity',
        'clinic_expense_category_id',
        'date',
        'price',
        'is_paid',
        'doctor_id',
        'creator_id',
        'updator_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'price' => 'decimal:2',
            'is_paid' => 'boolean',
            'date' => 'date',
            'creator_id' => 'integer',
            'updator_id' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Get all bill payment records for this expense (via polymorphic bills table).
     * Each Bill record represents one partial or full payment instalment.
     */
    public function bills(): MorphMany
    {
        return $this->morphMany(Bill::class, 'billable');
    }

    /**
     * Recalculate and persist is_paid based on bills sum vs total.
     * Called automatically whenever a linked Bill is saved or deleted.
     */
    public function syncIsPaid(): void
    {
        $paid  = (float) $this->bills()->sum('price');
        $total = (float) $this->total;

        $this->updateQuietly(['is_paid' => $total > 0 && $paid >= $total]);
    }

    /**
     * Get the expense category.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ClinicExpenseCategory::class, 'clinic_expense_category_id');
    }

    /**
     * Get the doctor associated with this expense.
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /**
     * Get the user who created this expense.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * Get the user who last updated this expense.
     */
    public function updator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updator_id');
    }

    /** An expense's full amount, in SQL. */
    private const TOTAL_SQL = '(COALESCE(clinic_expenses.quantity, 1) * clinic_expenses.price)';

    /** The sum of an expense's payments, in SQL. Binds the billable type. */
    private const PAID_SQL = '(SELECT COALESCE(SUM(expense_bills.price), 0) FROM bills AS expense_bills'
        .' WHERE expense_bills.billable_type = ? AND expense_bills.billable_id = clinic_expenses.id'
        .' AND expense_bills.deleted_at IS NULL)';

    /**
     * Expenses whose payments cover the full amount.
     *
     * Read from the bills, not the is_paid column: the column defaults to true, so
     * older expenses are flagged paid without any payment.
     */
    public function scopePaid($query)
    {
        return $query->whereRaw(self::TOTAL_SQL.' > 0 AND '.self::PAID_SQL.' >= '.self::TOTAL_SQL, [self::class]);
    }

    /**
     * Expenses with something left to pay, partly paid ones included.
     */
    public function scopeUnpaid($query)
    {
        return $query->whereRaw('('.self::TOTAL_SQL.' <= 0 OR '.self::PAID_SQL.' < '.self::TOTAL_SQL.')', [self::class]);
    }

    /**
     * Counts and amounts of the expenses in a query. A partly paid expense counts as
     * unpaid, with its amount split between paid and unpaid.
     *
     * @return array{count:int, paid_count:int, unpaid_count:int, total:float, paid:float, unpaid:float}
     */
    public static function paymentTotals($query): array
    {
        $expenses = (clone $query)->reorder()->toBase();
        $expenses->select([])
            ->selectRaw(self::TOTAL_SQL.' AS total')
            ->selectRaw(self::PAID_SQL.' AS paid', [self::class]);

        $row = $expenses->newQuery()->fromSub($expenses, 'expenses')->selectRaw(
            'COUNT(*) AS expenses_count,'
            .' COALESCE(SUM(CASE WHEN total > 0 AND paid >= total THEN 1 ELSE 0 END), 0) AS paid_count,'
            .' COALESCE(SUM(total), 0) AS total_amount,'
            .' COALESCE(SUM(CASE WHEN paid > total THEN total ELSE paid END), 0) AS paid_amount'
        )->first();

        return [
            'count' => (int) $row->expenses_count,
            'paid_count' => (int) $row->paid_count,
            'unpaid_count' => (int) $row->expenses_count - (int) $row->paid_count,
            'total' => (float) $row->total_amount,
            'paid' => (float) $row->paid_amount,
            'unpaid' => (float) $row->total_amount - (float) $row->paid_amount,
        ];
    }

    /**
     * Scope a query to filter by date range.
     */
    public function scopeDateBetween($query, $startDate, $endDate)
    {
        return $query->whereBetween('date', [$startDate, $endDate]);
    }

    /**
     * Scope a query to filter by start date (from).
     */
    public function scopeDateFrom($query, $date)
    {
        return $query->where('date', '>=', $date);
    }

    /**
     * Scope a query to filter by end date (to).
     */
    public function scopeDateTo($query, $date)
    {
        return $query->where('date', '<=', $date);
    }

    /**
     * Scope a query to filter by category.
     */
    public function scopeInCategory($query, $categoryId)
    {
        return $query->where('clinic_expense_category_id', $categoryId);
    }

    /**
     * Calculate the total amount for the expense.
     */
    public function getTotalAttribute(): float
    {
        return ($this->quantity ?? 1) * $this->price;
    }
}
