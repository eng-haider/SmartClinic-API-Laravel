<?php

namespace App\Repositories\Reports;

use App\Models\Bill;
use App\Models\CaseModel;
use App\Models\ClinicExpense;
use App\Models\Patient;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Status;
use App\Models\CaseCategory;
use App\Models\FromWhereCome;
use App\Models\ClinicExpenseCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ReportsRepository
{
    /**
     * Billable types that count as revenue (patient case payments).
     *
     * The bills table is polymorphic and shared across cases, clinic expenses,
     * reservations, etc. Because the morph map is non-enforcing, case bills may
     * be stored under any of these variants, so revenue queries must match all
     * of them. Mirrors the set used in App\Http\Resources\BillResource.
     */
    private const CASE_BILLABLE_TYPES = [
        'App\Models\Case',
        'App\Models\CaseModel',
        'Case',
        'CaseModel',
    ];

    /**
     * SQL expression for the date a bill belongs to in reports.
     *
     * bill_date is the business/payment date the clinic enters (it can be
     * backdated for case bills); created_at is only the row insert timestamp.
     * Bill/revenue reports must bucket and filter by bill_date so a bill shows
     * up in the period it was actually billed for — falling back to created_at
     * for any legacy row whose bill_date was never populated.
     */
    private const REVENUE_DATE_EXPR = 'COALESCE(bill_date, created_at)';

    /**
     * ============================
     * DASHBOARD OVERVIEW
     * ============================
     */

    /**
     * Get dashboard overview statistics
     */
    public function getDashboardOverview($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        return [
            'patients' => $this->getPatientsSummary($doctorId, $dateFrom, $dateTo),
            'bills' => $this->getBillsSummary($doctorId, $dateFrom, $dateTo),
            'reservations' => $this->getReservationsSummary($doctorId, $dateFrom, $dateTo),
            'cases' => $this->getCasesSummary($doctorId, $dateFrom, $dateTo),
            'expenses' => $this->getExpensesSummary($doctorId, $dateFrom, $dateTo),
        ];
    }

    /**
     * Get today's summary for quick stats
     */
    public function getTodaySummary($doctorId = null): array
    {
        $today = Carbon::today()->format('Y-m-d');
        
        return [
            'new_patients' => $this->getNewPatientsCount($doctorId, $today, $today),
            'reservations_today' => $this->getReservationsCountByDate($today, $doctorId),
            'revenue_today' => $this->getRevenueByDateRange($doctorId, $today, $today),
            'cases_today' => $this->getCasesCountByDateRange($doctorId, $today, $today),
            'expenses_today' => $this->getExpensesTotalByDateRange($doctorId, $today, $today),
        ];
    }

    /**
     * ============================
     * PATIENT STATISTICS
     * ============================
     */

    /**
     * Get patients summary counts
     */
    public function getPatientsSummary($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = Patient::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        $total = (clone $query)->count();
        $male = (clone $query)->where('sex', 1)->count();
        $female = (clone $query)->where('sex', 2)->count();
        
        return [
            'total' => $total,
            'male' => $male,
            'female' => $female,
            'male_percentage' => $total > 0 ? round(($male / $total) * 100, 2) : 0,
            'female_percentage' => $total > 0 ? round(($female / $total) * 100, 2) : 0,
        ];
    }

    /**
     * Get new patients count by date range
     */
    public function getNewPatientsCount($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): int
    {
        $query = Patient::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        return $query->count();
    }

    /**
     * Get patients grouped by source (from_where_come)
     */
    public function getPatientsBySource($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = Patient::query()
            ->select('from_where_come_id', DB::raw('COUNT(*) as count'))
            ->with('fromWhereCome:id,name,name_ar')
            ->groupBy('from_where_come_id');
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        $results = $query->get();
        
        return $results->map(function ($item) {
            return [
                'source_id' => $item->from_where_come_id,
                'source_name' => $item->fromWhereCome?->name ?? 'Unknown',
                'source_name_ar' => $item->fromWhereCome?->name_ar ?? 'غير معروف',
                'count' => $item->count,
            ];
        })->toArray();
    }

    /**
     * Get patients grouped by doctor
     */
    public function getPatientsByDoctor($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = Patient::query()
            ->select('doctor_id', DB::raw('COUNT(*) as count'))
            ->with('doctor:id,name,email')
            ->whereNotNull('doctor_id')
            ->groupBy('doctor_id');
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        $results = $query->get();
        
        return $results->map(function ($item) {
            return [
                'doctor_id' => $item->doctor_id,
                'doctor_name' => $item->doctor?->name ?? 'Unknown',
                'count' => $item->count,
            ];
        })->toArray();
    }

    /**
     * Get patients trend (grouped by period)
     */
    public function getPatientsTrend($doctorId = null, string $period = 'month', ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = Patient::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        return $this->groupByPeriod($query, 'created_at', $period);
    }

    /**
     * Get patients age distribution
     */
    public function getPatientsAgeDistribution($doctorId = null): array
    {
        $query = Patient::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $results = $query->select(
            DB::raw("
                CASE 
                    WHEN age < 18 THEN '0-17'
                    WHEN age BETWEEN 18 AND 30 THEN '18-30'
                    WHEN age BETWEEN 31 AND 45 THEN '31-45'
                    WHEN age BETWEEN 46 AND 60 THEN '46-60'
                    WHEN age > 60 THEN '60+'
                    ELSE 'Unknown'
                END as age_group
            "),
            DB::raw('COUNT(*) as count')
        )
        ->groupBy('age_group')
        ->orderByRaw("FIELD(age_group, '0-17', '18-30', '31-45', '46-60', '60+', 'Unknown')")
        ->get();
        
        return $results->toArray();
    }

    /**
     * ============================
     * BILL/REVENUE STATISTICS
     * ============================
     */

    /**
     * Bills of patients' cases: where every revenue figure starts.
     *
     * Bills are polymorphic: the table also holds clinic-expense, reservation and
     * standalone bills. A paid expense is stored as a paid bill, so counting those
     * would add money the clinic spent to its income.
     *
     * Deleting a case keeps its bills, and the totals go on counting that money as
     * collected. $listedOnly leaves out the bills of deleted cases and patients, as the
     * payments table does (ReportsTableRepository::getRevenuePayments), for figures
     * shown next to it.
     */
    private function caseBills($doctorId, ?string $dateFrom, ?string $dateTo, bool $listedOnly = false): Builder
    {
        $query = Bill::query()
            ->whereIn('billable_type', self::CASE_BILLABLE_TYPES)
            ->when($listedOnly, fn ($q) => $q->whereIn('billable_id', CaseModel::query()->select('id')->whereHas('patient')));

        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }

        $this->applyDateFilter($query, $dateFrom, $dateTo, self::REVENUE_DATE_EXPR);

        return $query;
    }

    /**
     * Get bills summary
     */
    public function getBillsSummary($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null, bool $listedOnly = false): array
    {
        $query = $this->caseBills($doctorId, $dateFrom, $dateTo, $listedOnly);

        $totalBills = (clone $query)->count();
        $paidBills = (clone $query)->where('is_paid', true)->count();
        $unpaidBills = (clone $query)->where('is_paid', false)->count();
        $totalRevenue = (clone $query)->where('is_paid', true)->sum('price') ?? 0;
        $totalOutstanding = (clone $query)->where('is_paid', false)->sum('price') ?? 0;
        
        return [
            'total_bills' => $totalBills,
            'paid_bills' => $paidBills,
            'unpaid_bills' => $unpaidBills,
            'total_revenue' => (int) $totalRevenue,
            'total_outstanding' => (int) $totalOutstanding,
            'collection_rate' => $totalBills > 0 ? round(($paidBills / $totalBills) * 100, 2) : 0,
        ];
    }

    /**
     * Get revenue by date range: payments collected for patient cases, see caseBills().
     */
    public function getRevenueByDateRange($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): int
    {
        return (int) $this->caseBills($doctorId, $dateFrom, $dateTo)->where('is_paid', true)->sum('price');
    }

    /**
     * Get revenue trend
     */
    public function getRevenueTrend($doctorId = null, string $period = 'month', ?string $dateFrom = null, ?string $dateTo = null, bool $listedOnly = false): array
    {
        $query = $this->caseBills($doctorId, $dateFrom, $dateTo, $listedOnly)->where('is_paid', true);

        return $this->groupByPeriodWithSum($query, self::REVENUE_DATE_EXPR, 'price', $period);
    }

    /**
     * Get revenue by doctor
     */
    public function getRevenueByDoctor($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $results = $this->caseBills($doctorId, $dateFrom, $dateTo)
            ->select('doctor_id', DB::raw('SUM(price) as total_revenue'), DB::raw('COUNT(*) as bills_count'))
            ->with('doctor:id,name,email')
            ->where('is_paid', true)
            ->whereNotNull('doctor_id')
            ->groupBy('doctor_id')
            ->get();

        return $results->map(function ($item) {
            return [
                'doctor_id' => $item->doctor_id,
                'doctor_name' => $item->doctor?->name ?? 'Unknown',
                'total_revenue' => (int) $item->total_revenue,
                'bills_count' => $item->bills_count,
            ];
        })->toArray();
    }

    /**
     * Get bills by payment status
     */
    public function getBillsByPaymentStatus($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = $this->caseBills($doctorId, $dateFrom, $dateTo);

        $paid = (clone $query)->where('is_paid', true)->count();
        $unpaid = (clone $query)->where('is_paid', false)->count();
        $total = $paid + $unpaid;
        
        return [
            ['status' => 'paid', 'count' => $paid, 'percentage' => $total > 0 ? round(($paid / $total) * 100, 2) : 0],
            ['status' => 'unpaid', 'count' => $unpaid, 'percentage' => $total > 0 ? round(($unpaid / $total) * 100, 2) : 0],
        ];
    }

    /**
     * ============================
     * RESERVATION STATISTICS
     * ============================
     */

    /**
     * Get reservations summary
     */
    public function getReservationsSummary($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = Reservation::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'reservation_start_date');
        
        $total = (clone $query)->count();
        $waiting = (clone $query)->where('is_waiting', true)->count();
        $notWaiting = (clone $query)->where('is_waiting', false)->count();
        
        return [
            'total' => $total,
            'waiting' => $waiting,
            'confirmed' => $notWaiting,
            'waiting_percentage' => $total > 0 ? round(($waiting / $total) * 100, 2) : 0,
        ];
    }

    /**
     * Get reservations count for a specific date
     */
    public function getReservationsCountByDate(string $date, $doctorId = null): int
    {
        $query = Reservation::query()
            ->whereDate('reservation_start_date', '<=', $date)
            ->whereDate('reservation_end_date', '>=', $date);
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        return $query->count();
    }

    /**
     * Get reservations by status
     */
    public function getReservationsByStatus($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = Reservation::query()
            ->select('status_id', DB::raw('COUNT(*) as count'))
            ->with('status:id,name_ar,name_en,color')
            ->whereNotNull('status_id')
            ->groupBy('status_id');
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'reservation_start_date');
        
        $results = $query->get();
        
        return $results->map(function ($item) {
            return [
                'status_id' => $item->status_id,
                'status_name' => $item->status?->name_en ?? 'Unknown',
                'status_name_ar' => $item->status?->name_ar ?? 'غير معروف',
                'color' => $item->status?->color ?? '#000000',
                'count' => $item->count,
            ];
        })->toArray();
    }

    /**
     * Get reservations by doctor
     */
    public function getReservationsByDoctor($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = Reservation::query()
            ->select('doctor_id', DB::raw('COUNT(*) as count'))
            ->with('doctor:id,name,email')
            ->whereNotNull('doctor_id')
            ->groupBy('doctor_id');
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'reservation_start_date');
        
        $results = $query->get();
        
        return $results->map(function ($item) {
            return [
                'doctor_id' => $item->doctor_id,
                'doctor_name' => $item->doctor?->name ?? 'Unknown',
                'count' => $item->count,
            ];
        })->toArray();
    }

    /**
     * Get reservations trend
     */
    public function getReservationsTrend($doctorId = null, string $period = 'month', ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = Reservation::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'reservation_start_date');
        
        return $this->groupByPeriod($query, 'reservation_start_date', $period);
    }

    /**
     * ============================
     * CASE STATISTICS
     * ============================
     */

    /**
     * Get cases summary
     */
    public function getCasesSummary($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = CaseModel::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        $total = (clone $query)->count();
        $paid = (clone $query)->where('is_paid', true)->count();
        $unpaid = (clone $query)->where('is_paid', false)->count();
        $totalValue = (clone $query)->sum('price') ?? 0;
        
        return [
            'total' => $total,
            'paid' => $paid,
            'unpaid' => $unpaid,
            'total_value' => (int) $totalValue,
            'paid_percentage' => $total > 0 ? round(($paid / $total) * 100, 2) : 0,
        ];
    }

    /**
     * Get cases count by date range
     */
    public function getCasesCountByDateRange($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): int
    {
        $query = CaseModel::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        return $query->count();
    }

    /**
     * Get cases by category
     */
    public function getCasesByCategory($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = CaseModel::query()
            ->select('case_categores_id', DB::raw('COUNT(*) as count'), DB::raw('SUM(price) as total_value'))
            ->with('category:id,name')
            ->whereNotNull('case_categores_id')
            ->groupBy('case_categores_id');
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        $results = $query->get();
        
        return $results->map(function ($item) {
            return [
                'category_id' => $item->case_categores_id,
                'category_name' => $item->category?->name ?? 'Unknown',
                'count' => $item->count,
                'total_value' => (int) $item->total_value,
            ];
        })->toArray();
    }

    /**
     * Get cases by status
     */
    public function getCasesByStatus($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = CaseModel::query()
            ->select('status_id', DB::raw('COUNT(*) as count'))
            ->with('status:id,name_ar,name_en,color')
            ->whereNotNull('status_id')
            ->groupBy('status_id');
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        $results = $query->get();
        
        return $results->map(function ($item) {
            return [
                'status_id' => $item->status_id,
                'status_name' => $item->status?->name_en ?? 'Unknown',
                'status_name_ar' => $item->status?->name_ar ?? 'غير معروف',
                'color' => $item->status?->color ?? '#000000',
                'count' => $item->count,
            ];
        })->toArray();
    }

    /**
     * Get cases by doctor
     */
    public function getCasesByDoctor($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = CaseModel::query()
            ->select('doctor_id', DB::raw('COUNT(*) as count'), DB::raw('SUM(price) as total_value'))
            ->with('doctor:id,name,email')
            ->whereNotNull('doctor_id')
            ->groupBy('doctor_id');
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        $results = $query->get();
        
        return $results->map(function ($item) {
            return [
                'doctor_id' => $item->doctor_id,
                'doctor_name' => $item->doctor?->name ?? 'Unknown',
                'count' => $item->count,
                'total_value' => (int) $item->total_value,
            ];
        })->toArray();
    }

    /**
     * Get cases trend
     */
    public function getCasesTrend($doctorId = null, string $period = 'month', ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = CaseModel::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'created_at');
        
        return $this->groupByPeriod($query, 'created_at', $period);
    }

    /**
     * ============================
     * EXPENSE STATISTICS
     * ============================
     */

    /**
     * Get expenses summary
     */
    public function getExpensesSummary($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = ClinicExpense::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'date');
        
        $total = (clone $query)->count();
        $paid = (clone $query)->where('is_paid', true)->count();
        $unpaid = (clone $query)->where('is_paid', false)->count();
        $totalAmount = (clone $query)->selectRaw('SUM(COALESCE(quantity, 1) * price) as total')->value('total') ?? 0;
        $paidAmount = (clone $query)->where('is_paid', true)->selectRaw('SUM(COALESCE(quantity, 1) * price) as total')->value('total') ?? 0;
        $unpaidAmount = (clone $query)->where('is_paid', false)->selectRaw('SUM(COALESCE(quantity, 1) * price) as total')->value('total') ?? 0;
        
        return [
            'total_expenses' => $total,
            'paid_expenses' => $paid,
            'unpaid_expenses' => $unpaid,
            'total_amount' => round((float) $totalAmount, 2),
            'paid_amount' => round((float) $paidAmount, 2),
            'unpaid_amount' => round((float) $unpaidAmount, 2),
        ];
    }

    /**
     * Get expenses total by date range
     */
    public function getExpensesTotalByDateRange($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): float
    {
        $query = ClinicExpense::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'date');
        
        return round((float) ($query->selectRaw('SUM(COALESCE(quantity, 1) * price) as total')->value('total') ?? 0), 2);
    }

    /**
     * Get expenses by category
     */
    public function getExpensesByCategory($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = ClinicExpense::query()
            ->select('clinic_expense_category_id', DB::raw('COUNT(*) as count'), DB::raw('SUM(COALESCE(quantity, 1) * price) as total_amount'))
            ->with('category:id,name')
            ->whereNotNull('clinic_expense_category_id')
            ->groupBy('clinic_expense_category_id');
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'date');
        
        $results = $query->get();
        
        return $results->map(function ($item) {
            return [
                'category_id' => $item->clinic_expense_category_id,
                'category_name' => $item->category?->name ?? 'Unknown',
                'count' => $item->count,
                'total_amount' => round((float) $item->total_amount, 2),
            ];
        })->toArray();
    }

    /**
     * Get expenses trend
     */
    public function getExpensesTrend($doctorId = null, string $period = 'month', ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = ClinicExpense::query();
        
        if ($doctorId) {
            $query->where('doctor_id', $doctorId);
        }
        
        $this->applyDateFilter($query, $dateFrom, $dateTo, 'date');
        
        return $this->groupByPeriodWithSum($query, 'date', DB::raw('COALESCE(quantity, 1) * price'), $period);
    }

    /**
     * ============================
     * FINANCIAL REPORTS
     * ============================
     */

    /**
     * Get profit/loss report
     */
    public function getProfitLossReport($doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $revenue = $this->getRevenueByDateRange($doctorId, $dateFrom, $dateTo);
        $expenses = $this->getExpensesTotalByDateRange($doctorId, $dateFrom, $dateTo);
        $profitLoss = $revenue - $expenses;
        
        return [
            'total_revenue' => $revenue,
            'total_expenses' => $expenses,
            'profit_loss' => round($profitLoss, 2),
            'profit_margin' => $revenue > 0 ? round(($profitLoss / $revenue) * 100, 2) : 0,
            'is_profit' => $profitLoss >= 0,
        ];
    }

    /**
     * Get profit/loss trend
     */
    public function getProfitLossTrend($doctorId = null, string $period = 'month', ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $revenueTrend = $this->getRevenueTrend($doctorId, $period, $dateFrom, $dateTo);
        $expensesTrend = $this->getExpensesTrend($doctorId, $period, $dateFrom, $dateTo);
        
        // Combine trends
        $combined = [];
        $allPeriods = array_unique(array_merge(
            array_column($revenueTrend, 'period'),
            array_column($expensesTrend, 'period')
        ));
        sort($allPeriods);
        
        foreach ($allPeriods as $periodKey) {
            $revenue = 0;
            $expenses = 0;
            
            foreach ($revenueTrend as $r) {
                if ($r['period'] === $periodKey) {
                    $revenue = $r['total'];
                    break;
                }
            }
            
            foreach ($expensesTrend as $e) {
                if ($e['period'] === $periodKey) {
                    $expenses = $e['total'];
                    break;
                }
            }
            
            $combined[] = [
                'period' => $periodKey,
                'revenue' => $revenue,
                'expenses' => $expenses,
                'profit_loss' => round($revenue - $expenses, 2),
            ];
        }
        
        return $combined;
    }

    /**
     * ============================
     * DOCTOR PERFORMANCE
     * ============================
     */

    /**
     * Get doctor performance statistics
     */
    public function getDoctorPerformance($doctorIdFilter = null, ?int $doctorId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $query = User::query()
            ->whereHas('roles', function ($q) {
                $q->whereIn('name', ['doctor', 'clinic_super_doctor', 'super_admin']);
            });
        
        if ($doctorId) {
            $query->where('id', $doctorId);
        }
        
        $doctors = $query->get();
        
        $result = [];
        foreach ($doctors as $doctor) {
            $casesQuery = CaseModel::where('doctor_id', $doctor->id);
            // Case bills only: a paid expense is a paid bill too (see caseBills())
            $billsQuery = Bill::where('doctor_id', $doctor->id)->where('is_paid', true)->whereIn('billable_type', self::CASE_BILLABLE_TYPES);
            $reservationsQuery = Reservation::where('doctor_id', $doctor->id);
            $patientsQuery = Patient::where('doctor_id', $doctor->id);
            
            $this->applyDateFilter($casesQuery, $dateFrom, $dateTo, 'created_at');
            $this->applyDateFilter($billsQuery, $dateFrom, $dateTo, 'created_at');
            $this->applyDateFilter($reservationsQuery, $dateFrom, $dateTo, 'reservation_start_date');
            $this->applyDateFilter($patientsQuery, $dateFrom, $dateTo, 'created_at');
            
            $result[] = [
                'doctor_id' => $doctor->id,
                'doctor_name' => $doctor->name,
                'doctor_email' => $doctor->email,
                'total_patients' => $patientsQuery->count(),
                'total_cases' => $casesQuery->count(),
                'total_reservations' => $reservationsQuery->count(),
                'total_revenue' => (int) ($billsQuery->sum('price') ?? 0),
            ];
        }
        
        return $result;
    }

    /**
     * ============================
     * HELPER METHODS
     * ============================
     */

    /**
     * Apply date filter to query
     */
    protected function applyDateFilter($query, ?string $dateFrom, ?string $dateTo, string $column = 'created_at'): void
    {
        // A raw SQL expression (e.g. COALESCE(bill_date, created_at)) must be
        // compared via whereRaw so it isn't quoted as a single column identifier.
        $isExpression = str_contains($column, '(');

        if ($dateFrom) {
            // Start of the day
            $isExpression
                ? $query->whereRaw("{$column} >= ?", [$dateFrom . ' 00:00:00'])
                : $query->where($column, '>=', $dateFrom . ' 00:00:00');
        }
        if ($dateTo) {
            // End of the day (23:59:59)
            $isExpression
                ? $query->whereRaw("{$column} <= ?", [$dateTo . ' 23:59:59'])
                : $query->where($column, '<=', $dateTo . ' 23:59:59');
        }
    }

    /**
     * Group query by period (day, week, month, year)
     */
    protected function groupByPeriod($query, string $column, string $period = 'month'): array
    {
        $format = match ($period) {
            'day' => '%Y-%m-%d',
            'week' => '%Y-%u',
            'month' => '%Y-%m',
            'year' => '%Y',
            default => '%Y-%m',
        };
        
        return $query
            ->select(DB::raw("DATE_FORMAT({$column}, '{$format}') as period"), DB::raw('COUNT(*) as count'))
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->toArray();
    }

    /**
     * Group query by period with sum
     */
    protected function groupByPeriodWithSum($query, string $dateColumn, $sumColumn, string $period = 'month'): array
    {
        $format = match ($period) {
            'day' => '%Y-%m-%d',
            'week' => '%Y-%u',
            'month' => '%Y-%m',
            'year' => '%Y',
            default => '%Y-%m',
        };
        
        $sumExpression = is_string($sumColumn) ? "SUM({$sumColumn})" : "SUM({$sumColumn->getValue(DB::connection()->getQueryGrammar())})";
        
        return $query
            ->select(DB::raw("DATE_FORMAT({$dateColumn}, '{$format}') as period"), DB::raw("{$sumExpression} as total"))
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->map(function ($item) {
                return [
                    'period' => $item->period,
                    'total' => round((float) $item->total, 2),
                ];
            })
            ->toArray();
    }
}
