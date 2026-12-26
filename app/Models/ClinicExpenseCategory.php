<?php

namespace App\Models;

use App\Traits\RecordsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClinicExpenseCategory extends Model
{
    use HasFactory, SoftDeletes, RecordsActivity;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'clinic_expense_categories';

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
        'description',
        'is_active',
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
            'is_active' => 'boolean',
            'creator_id' => 'integer',
            'updator_id' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Get the expenses in this category.
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(ClinicExpense::class, 'clinic_expense_category_id');
    }

    /**
     * Get the user who created this category.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * Get the user who last updated this category.
     */
    public function updator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updator_id');
    }

    /**
     * Scope a query to only include active categories.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope to include the number of expenses. The amounts come from the accessors below.
     */
    public function scopeWithExpenseTotals($query)
    {
        return $query->select('clinic_expense_categories.*')->withCount('expenses');
    }

    /** @var array{count:int, paid_count:int, unpaid_count:int, total:float, paid:float, unpaid:float}|null */
    private ?array $paymentTotals = null;

    /**
     * Paid and unpaid totals of this category's expenses, read once per instance.
     */
    private function paymentTotals(): array
    {
        return $this->paymentTotals ??= ClinicExpense::paymentTotals($this->expenses()->getQuery());
    }

    /**
     * Get the total amount of all expenses in this category.
     */
    public function getTotalExpensesAmountAttribute(): float
    {
        return $this->paymentTotals()['total'];
    }

    /**
     * Get the amount paid on the expenses in this category.
     */
    public function getTotalPaidAmountAttribute(): float
    {
        return $this->paymentTotals()['paid'];
    }

    /**
     * Get the amount still to pay on the expenses in this category.
     */
    public function getTotalUnpaidAmountAttribute(): float
    {
        return $this->paymentTotals()['unpaid'];
    }

    /**
     * Get the count of paid expenses in this category.
     */
    public function getPaidExpensesCountAttribute(): int
    {
        return $this->paymentTotals()['paid_count'];
    }

    /**
     * Get the count of unpaid expenses in this category.
     */
    public function getUnpaidExpensesCountAttribute(): int
    {
        return $this->paymentTotals()['unpaid_count'];
    }
}
