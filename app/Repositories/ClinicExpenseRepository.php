<?php

namespace App\Repositories;

use App\Models\ClinicExpense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\AllowedFilter;

class ClinicExpenseRepository
{
    /**
     * Get the query builder instance
     */
    protected function query(): Builder
    {
        return ClinicExpense::query();
    }

    /**
     * Get the QueryBuilder instance with all allowed filters and sorts
     */
    protected function queryBuilder(): QueryBuilder
    {
        return QueryBuilder::for(ClinicExpense::class)
            ->allowedFilters([
                'name',
                'clinic_expense_category_id',
                AllowedFilter::callback('is_paid', function ($query, $value) {
                    $paid = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($paid !== null && $value !== '') {
                        $paid ? $query->paid() : $query->unpaid();
                    }
                }),
                'doctor_id',
                AllowedFilter::scope('date_from', 'dateFrom'),
                AllowedFilter::scope('date_to', 'dateTo'),
            ])
            ->allowedSorts([
                'id',
                'name',
                'date',
                'price',
                'quantity',
                'is_paid',
                'created_at',
                'updated_at',
            ])
            ->allowedIncludes([
                'category',
                'doctor',
                'creator',
                'updator',
                'bills',
            ])
            ->defaultSort('-date');
    }

    /**
     * Get all expenses with filters and pagination. $doctorId: only that doctor's expenses.
     */
    public function getAllWithFilters(array $filters, int $perPage = 15, ?int $doctorId = null): LengthAwarePaginator
    {
        $query = $this->queryBuilder()->when($doctorId !== null, fn ($q) => $q->where('doctor_id', $doctorId));
        
        return $query->paginate($perPage);
    }

    /**
     * Get expense by ID — respects ?include= query parameter
     */
    public function getById(int $id): ?ClinicExpense
    {
        return $this->queryBuilder()
            ->with(['category', 'doctor', 'creator', 'updator'])
            ->find($id);
    }

    /**
     * Create a new expense. When is_paid=true is passed, a covering Bill is
     * created for the full amount so is_paid is derived from real payments
     * (kept in sync via Bill::saved() → ClinicExpense::syncIsPaid()).
     */
    public function create(array $data): ClinicExpense
    {
        $shouldBePaid = (bool) ($data['is_paid'] ?? false);
        // Unpaid until a Bill covers it (the column itself defaults to true).
        $data['is_paid'] = false;

        return DB::transaction(function () use ($data, $shouldBePaid) {
            $expense = $this->query()->create($data);

            if ($shouldBePaid) {
                $this->createCoveringBill($expense);
            }

            return $expense->refresh();
        });
    }

    /**
     * Update an expense. When is_paid toggles true, a covering Bill is created
     * for the remaining balance; when it toggles false, all bills are removed.
     */
    public function update(int $id, array $data): ClinicExpense
    {
        return DB::transaction(function () use ($id, $data) {
            $expense = $this->query()->findOrFail($id);

            $paidIntent = array_key_exists('is_paid', $data) ? (bool) $data['is_paid'] : null;
            unset($data['is_paid']); // Bills are the source of truth.

            $wasPaid = $this->query()->whereKey($id)->paid()->exists();

            $expense->update($data);

            if ($paidIntent === true) {
                $this->createCoveringBill($expense);
            } elseif ($paidIntent === false && $wasPaid) {
                $expense->bills()->get()->each->delete();
            }

            // The price or quantity may have changed too
            $expense->syncIsPaid();

            return $expense->fresh(['category', 'doctor', 'creator', 'updator']);
        });
    }

    /**
     * Create a Bill that covers the remaining unpaid balance of an expense.
     * Bill::saved() calls ClinicExpense::syncIsPaid() so is_paid stays in sync.
     */
    private function createCoveringBill(ClinicExpense $expense): void
    {
        $alreadyPaid = (int) $expense->bills()->sum('price');
        $total       = (int) round(($expense->quantity ?? 1) * $expense->price);
        $remaining   = $total - $alreadyPaid;

        if ($remaining <= 0) {
            return;
        }

        \App\Models\Bill::create([
            'billable_id'   => $expense->id,
            'billable_type' => \App\Models\ClinicExpense::class,
            'price'         => $remaining,
            'doctor_id'     => $expense->doctor_id,
            'bill_date'     => now(),
        ]);
    }

    /**
     * Delete an expense (soft delete)
     */
    public function delete(int $id): bool
    {
        $expense = $this->query()->findOrFail($id);
        
        return $expense->delete();
    }

    

    /**
     * Get expenses by category
     */
    public function getByCategory(int $categoryId, int $perPage = 15): LengthAwarePaginator
    {
        return $this->query()
            ->where('clinic_expense_category_id', $categoryId)
            ->with(['doctor'])
            ->orderByDesc('date')
            ->paginate($perPage);
    }

    /**
     * Get expenses by date range
     */
    public function getByDateRange(string $startDate, string $endDate, ?int $doctorId = null): \Illuminate\Database\Eloquent\Collection
    {
        $query = $this->query()
            ->whereBetween('date', [$startDate, $endDate])
            ->when($doctorId !== null, fn ($q) => $q->where('doctor_id', $doctorId))
            ->with(['category', 'doctor']);
        
        return $query->orderByDesc('date')->get();
    }

    /**
     * Mark all unpaid expenses within a date range as paid.
     * Creates a covering Bill for each expense that still has a remaining balance.
     * Returns counts of processed and skipped expenses.
     */
    public function bulkMarkAsPaidByDateRange(string $startDate, string $endDate, ?int $categoryId = null, ?int $doctorId = null): array
    {
        $expenses = $this->query()
            ->whereBetween('date', [$startDate, $endDate])
            ->when($doctorId !== null, fn ($q) => $q->where('doctor_id', $doctorId))
            ->unpaid()
            ->when($categoryId, fn($q) => $q->where('clinic_expense_category_id', $categoryId))
            ->get();

        $marked  = 0;
        $skipped = 0;

        foreach ($expenses as $expense) {
            $alreadyPaid = (int) $expense->bills()->sum('price');
            $total       = (int) round(($expense->quantity ?? 1) * $expense->price);
            $remaining   = $total - $alreadyPaid;

            if ($remaining > 0) {
                \App\Models\Bill::create([
                    'billable_id'   => $expense->id,
                    'billable_type' => \App\Models\ClinicExpense::class,
                    'price'         => $remaining,
                    'doctor_id'     => $expense->doctor_id,
                    'bill_date'     => now(),
                ]);
                // is_paid synced automatically via Bill::saved() → syncIsPaid()
                $marked++;
            } else {
                $expense->updateQuietly(['is_paid' => true]);
                $skipped++;
            }
        }

        return [
            'marked'  => $marked,
            'skipped' => $skipped,
            'total'   => $expenses->count(),
        ];
    }

    /**
     * Get total expenses
     */
    public function getTotal(?string $startDate = null, ?string $endDate = null): float
    {
        $query = $this->query();
        
        if ($startDate && $endDate) {
            $query->whereBetween('date', [$startDate, $endDate]);
        }
        
        return $query->sum(DB::raw('price * COALESCE(quantity, 1)'));
    }

    /**
     * Get unpaid expenses
     */
    public function getUnpaid(?int $doctorId = null): \Illuminate\Database\Eloquent\Collection
    {
        return $this->query()
            ->unpaid()
            ->when($doctorId !== null, fn ($q) => $q->where('doctor_id', $doctorId))
            ->with(['category', 'doctor'])
            ->orderByDesc('date')
            ->get();
    }

    /**
     * Mark expense as paid — creates a covering Bill for any remaining balance.
     */
    public function markAsPaid(int $id): ClinicExpense
    {
        $expense = $this->query()->findOrFail($id);

        $alreadyPaid = (int) $expense->bills()->sum('price');
        $total       = (int) round(($expense->quantity ?? 1) * $expense->price);
        $remaining   = $total - $alreadyPaid;

        if ($remaining > 0) {
            \App\Models\Bill::create([
                'billable_id'   => $expense->id,
                'billable_type' => \App\Models\ClinicExpense::class,
                'price'         => $remaining,
                'doctor_id'     => $expense->doctor_id,
                'bill_date'     => now(),
            ]);
            // is_paid is synced automatically via Bill::saved() → syncIsPaid()
        } else {
            $expense->update(['is_paid' => true]);
        }

        return $expense->fresh();
    }

    /**
     * Mark expense as unpaid — removes all bill instalments.
     */
    public function markAsUnpaid(int $id): ClinicExpense
    {
        $expense = $this->query()->findOrFail($id);

        // One by one: a bulk delete fires no Bill::deleted(), which syncs is_paid
        $expense->bills()->get()->each->delete();
        $expense->syncIsPaid();

        return $expense->fresh();
    }

    /**
     * Get expense statistics
     */
    public function getStatistics(?string $startDate = null, ?string $endDate = null, ?int $doctorId = null): array
    {
        $query = $this->query()->when($doctorId !== null, fn ($q) => $q->where('doctor_id', $doctorId));
        
        if ($startDate && $endDate) {
            $query->whereBetween('date', [$startDate, $endDate]);
        }
        
        $totals = ClinicExpense::paymentTotals($query);

        return [
            'total_expenses' => $totals['total'],
            'paid_expenses' => $totals['paid'],
            'unpaid_expenses' => $totals['unpaid'],
            'total_count' => $totals['count'],
        ];
    }

    /**
     * Get the expenses summary card (total / paid / unpaid) for a date or range.
     *
     * Paid is derived from the linked Bills (the source of truth for payments),
     * so partially-paid expenses are split correctly. Unpaid = total - paid.
     * When no dates are given, all expenses are included.
     */
    public function getDateSummary(?string $from = null, ?string $to = null, ?int $doctorId = null): array
    {
        $expenseQuery = $this->query()
            ->when($doctorId !== null, fn ($q) => $q->where('doctor_id', $doctorId))
            ->when($from, fn ($q) => $q->where('date', '>=', $from))
            ->when($to, fn ($q) => $q->where('date', '<=', $to));

        $total = (float) (clone $expenseQuery)->sum(DB::raw('price * COALESCE(quantity, 1)'));
        $count = (clone $expenseQuery)->count();

        $paid = (float) \App\Models\Bill::query()
            ->where('billable_type', ClinicExpense::class)
            ->whereIn('billable_id', (clone $expenseQuery)->select('id'))
            ->sum('price');

        $unpaid = max($total - $paid, 0);

        return [
            'total' => $total,
            'paid' => $paid,
            'unpaid' => $unpaid,
            'count' => $count,
            'currency' => 'IQD',
        ];
    }

    /**
     * Get summary statistics for filtered expenses
     */
    public function getFilteredSummary(array $filters, ?int $doctorId = null): array
    {
        $query = $this->queryBuilder()->when($doctorId !== null, fn ($q) => $q->where('doctor_id', $doctorId));
        
        $totals = ClinicExpense::paymentTotals($query);

        return [
            'expenses_count' => $totals['count'],
            'paid_expenses_count' => $totals['paid_count'],
            'unpaid_expenses_count' => $totals['unpaid_count'],
            'total_expenses_amount' => $totals['total'],
            'total_paid_amount' => $totals['paid'],
            'total_unpaid_amount' => $totals['unpaid'],
        ];
    }
}
