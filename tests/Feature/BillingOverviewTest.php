<?php

namespace Tests\Feature;

use App\Http\Middleware\InitializeTenancyByHeader;
use App\Http\Middleware\JwtMiddleware;
use App\Models\CaseModel;
use App\Models\User;
use App\Repositories\BillRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class BillingOverviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never migrate or reset a clinic.
        config([
            'database.default' => 'billing_test',
            'database.connections.billing_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
        ]);
        DB::purge('billing_test');
        $this->createSchema();
        $this->withoutMiddleware([JwtMiddleware::class, InitializeTenancyByHeader::class]);
        $this->authorizeBilling(true);
    }

    public function test_period_matches_payment_dates_but_preserves_lifetime_case_balances(): void
    {
        $patient = $this->patient('Old patient', '0770011');
        DB::table('patients')->where('id', $patient)->update(['created_at' => '2020-01-01 00:00:00']);
        $case = $this->caseFor($patient, 300, 1);
        $this->caseFor($patient, 100, 1);
        $this->billFor($case, 50, true, '2026-01-01 10:00:00');
        $payment = $this->billFor($case, 50, true, '2026-09-09 23:59:59');
        $this->billFor($case, 40, true, '2026-10-01 00:00:00');
        $otherDoctor = $this->caseFor($patient, 100, 2);
        $this->billFor($otherDoctor, 100, true, '2026-09-09 11:00:00');
        $noPeriodPayment = $this->patient('Only old payments', '0770022');
        $otherCase = $this->caseFor($noPeriodPayment, 200, 1);
        $this->billFor($otherCase, 20, true, '2026-01-01 00:00:00');
        $this->billFor($otherCase, 180, false, '2026-09-09 12:00:00');
        $unbilled = $this->patient('Never paid', '0770033');
        $this->caseFor($unbilled, 100, 1);

        $filters = '?doctor_id=1&date_from=2026-09-09&date_to=2026-09-09';
        $this->getJson('/api/bills/patient-balances'.$filters)->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $patient)
            ->assertJsonPath('data.0.case_count', 2)->assertJsonPath('data.0.total_price', 400)
            ->assertJsonPath('data.0.paid_amount', 140)->assertJsonPath('data.0.period_paid_amount', 50)
            ->assertJsonPath('data.0.unpaid_amount', 260)->assertJsonPath('data.0.last_payment_at', '2026-09-09 23:59:59')
            ->assertJsonPath('summary.period_paid_amount', 50)->assertJsonPath('summary.unpaid_amount', 260);
        $this->getJson('/api/bills/payments'.$filters.'&patient_id='.$patient)->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $payment);
        $this->getJson('/api/bills/patient-balances?doctor_id=1')->assertOk()
            ->assertJsonPath('pagination.total', 3);
    }

    public function test_payment_export_obeys_patient_status_and_period_filters(): void
    {
        $paid = $this->patient('Paid', '0770001');
        $case = $this->caseFor($paid, 100);
        $this->billFor($case, 40, true, '2026-08-01 10:00:00');
        $paidBill = $this->billFor($case, 60, true, '2026-09-09 10:00:00');
        $partial = $this->patient('Partial', '0770002');
        $partialCase = $this->caseFor($partial, 200);
        $partialBill = $this->billFor($partialCase, 80, true, '2026-09-09 12:00:00');
        foreach (['paid' => [$paid, $paidBill, 60], 'unpaid' => [$partial, $partialBill, 80]] as $status => [$patientId, $billId, $amount]) {
            $filter = '?date_from=2026-09-01&date_to=2026-09-30&payment_status='.$status;
            $this->getJson('/api/bills/patient-balances'.$filter)->assertOk()
                ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $patientId)
                ->assertJsonPath('summary.period_paid_amount', $amount);
            $this->getJson('/api/bills/payments'.$filter)->assertOk()
                ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $billId)
                ->assertJsonPath('summary.paid_amount', $amount);
        }
    }

    public function test_period_validation_open_boundaries_and_amount_sorting(): void
    {
        $patient = $this->patient('Patient', '0770001');
        $case = $this->caseFor($patient, 100);
        $this->billFor($case, 20, true, '2026-09-01 00:00:00');
        $this->billFor($case, 30, true, '2026-09-09 23:59:59');
        $this->getJson('/api/bills/patient-balances?date_from=2026-09-10&date_to=2026-09-01')->assertUnprocessable();
        $this->getJson('/api/bills/patient-balances?date_from=invalid')->assertUnprocessable();
        $this->getJson('/api/bills/patient-balances?date_to=2026-09-01&sort=-period_paid_amount')->assertOk()
            ->assertJsonPath('data.0.period_paid_amount', 20)->assertJsonPath('data.0.unpaid_amount', 50);
        $this->getJson('/api/bills/patient-balances?date_from=2026-09-09')->assertOk()
            ->assertJsonPath('data.0.period_paid_amount', 30)->assertJsonPath('data.0.unpaid_amount', 50);
    }

    public function test_balances_count_cases_once_and_keep_unbilled_cases_and_per_case_debt(): void
    {
        $partial = $this->patient('Partial', '0770111');
        $firstCase = $this->caseFor($partial, 100);
        $this->caseFor($partial, 200);
        $this->billFor($firstCase, 40, true, '2026-09-01 08:00:00');
        $this->billFor($firstCase, 10, true, '2026-09-02 08:00:00', ['billable_type' => 'CaseModel']);
        $this->billFor($firstCase, 999, false, '2026-09-09 08:00:00');

        $overpaid = $this->patient('Overpaid one case', '0770222');
        $overpaidCase = $this->caseFor($overpaid, 100);
        $this->caseFor($overpaid, 40);
        $this->billFor($overpaidCase, 150, true, '2026-09-03 10:00:00');

        $unbilled = $this->patient('No payments', '0770333');
        $this->caseFor($unbilled, 80);
        $this->patient('No cases', '0770444');

        $response = $this->getJson('/api/bills/patient-balances')->assertOk()
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('summary', [
                'total_price' => 520, 'paid_amount' => 200, 'unpaid_amount' => 370, 'patient_count' => 3,
            ])
            ->assertJsonPath('data.0.id', $overpaid)
            ->assertJsonPath('data.0.unpaid_amount', 40)
            ->assertJsonPath('data.0.payment_status', 'unpaid')
            ->assertJsonPath('data.1.id', $partial)
            ->assertJsonPath('data.1.case_count', 2)
            ->assertJsonPath('data.1.total_price', 300)
            ->assertJsonPath('data.1.paid_amount', 50)
            ->assertJsonPath('data.1.unpaid_amount', 250)
            ->assertJsonPath('data.1.last_payment_at', '2026-09-02 08:00:00')
            ->assertJsonPath('data.2.id', $unbilled)
            ->assertJsonPath('data.2.last_payment_at', null);

        $this->assertCount(3, $response->json('data'));
    }

    public function test_balances_filter_name_phone_status_and_doctor_before_summary_and_pagination(): void
    {
        $paid = $this->patient('سارة أحمد', '07701234567');
        $paidCase = $this->caseFor($paid, 100, 1);
        $this->caseFor($paid, 300, 2);
        $this->billFor($paidCase, 100, true, '2026-09-01 10:00:00');
        $unpaid = $this->patient('ليلى', '07807654321');
        $this->caseFor($unpaid, 50, 1);

        $this->getJson('/api/bills/patient-balances?doctor_id=1&payment_status=paid&search='.urlencode('سارة'))
            ->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $paid)
            ->assertJsonPath('data.0.payment_status', 'paid')
            ->assertJsonPath('summary.total_price', 100)
            ->assertJsonPath('summary.unpaid_amount', 0);
        $this->getJson('/api/bills/patient-balances?payment_status=unpaid&search=7654321')
            ->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $unpaid);

        $this->getJson('/api/bills/patient-balances?sort=-total_price&per_page=1&page=2')
            ->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('pagination.last_page', 2)
            ->assertJsonPath('pagination.current_page', 2)->assertJsonPath('data.0.id', $unpaid)
            ->assertJsonPath('summary.total_price', 450);
    }

    public function test_balances_return_and_find_the_old_card_number(): void
    {
        $carded = $this->patient('زينب', '07701112222');
        DB::table('patients')->where('id', $carded)->update(['qr_code' => 'f5379626']);
        $this->caseFor($carded, 100);
        $plain = $this->patient('مريم', '07703334444');
        $this->caseFor($plain, 50);

        $this->getJson('/api/bills/patient-balances?search=f5379626')
            ->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $carded)->assertJsonPath('data.0.qr_code', 'f5379626');
        // Exact match only: part of a card number finds nobody
        $this->getJson('/api/bills/patient-balances?search=5379')
            ->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson('/api/bills/patient-balances?sort=-total_price')
            ->assertOk()->assertJsonPath('data.1.id', $plain)->assertJsonPath('data.1.qr_code', null);
        // The patient accounts report (the raffle reads it) passes the card number through
        $report = app(\App\Repositories\Reports\ReportsTableRepository::class)
            ->getPatientAccounts(['sort' => '-total_price'])['records']->items();
        $this->assertSame(['f5379626', null], array_column($report, 'qr_code'));
    }

    public function test_case_period_scopes_cases_by_creation_date_but_keeps_lifetime_payments(): void
    {
        $patient = $this->patient('Mixed periods', '0770555');
        $inRange = $this->caseFor($patient, 300, 1);
        DB::table('cases')->where('id', $inRange)->update(['created_at' => '2026-09-30 23:59:59']);
        $this->billFor($inRange, 50, true, '2026-01-01 10:00:00'); // paid before the range, still counts
        $this->billFor($inRange, 20, true, '2026-09-15 10:00:00');
        $before = $this->caseFor($patient, 1000, 1);
        DB::table('cases')->where('id', $before)->update(['created_at' => '2026-08-31 23:59:59']);
        $this->billFor($before, 10, true, '2026-09-10 10:00:00'); // payment in range for an out-of-range case
        $otherDoctor = $this->caseFor($patient, 500, 2);
        DB::table('cases')->where('id', $otherDoctor)->update(['created_at' => '2026-09-10 10:00:00']);
        $onlyOld = $this->patient('Only old cases', '0770666');
        $old = $this->caseFor($onlyOld, 200, 1);
        DB::table('cases')->where('id', $old)->update(['created_at' => '2026-07-01 10:00:00']);

        $this->getJson('/api/bills/patient-balances?doctor_id=1&payment_status=unpaid&case_date_from=2026-09-01&case_date_to=2026-09-30')
            ->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $patient)
            ->assertJsonPath('data.0.case_count', 1)->assertJsonPath('data.0.total_price', 300)
            ->assertJsonPath('data.0.paid_amount', 70)->assertJsonPath('data.0.unpaid_amount', 230)
            ->assertJsonPath('summary.unpaid_amount', 230)->assertJsonPath('summary.patient_count', 1)
            ->assertJsonMissingPath('summary.period_paid_amount');
        $this->getJson('/api/bills/patient-balances?case_date_from=2026-10-01')
            ->assertOk()->assertJsonPath('pagination.total', 0)->assertJsonPath('summary.unpaid_amount', 0);
        $this->getJson('/api/bills/patient-balances?case_date_to=2026-08-31')
            ->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('summary.total_price', 1200);
    }

    public function test_statistics_total_unpaid_matches_case_period_balances(): void
    {
        $patient = $this->patient('Installments', '0770777');
        $inRange = $this->caseFor($patient, 400000, 1);
        DB::table('cases')->where('id', $inRange)->update(['created_at' => '2026-09-01 15:00:00']); // end day, afternoon
        $this->billFor($inRange, 150000, true, '2026-07-01 10:00:00'); // paid before the range, still reduces remaining
        $this->billFor($inRange, 50000, true, '2026-08-30 17:47:32');
        $older = $this->caseFor($patient, 100000, 1);
        DB::table('cases')->where('id', $older)->update(['created_at' => '2026-05-01 10:00:00']);
        $this->billFor($older, 20010, true, '2026-08-15 09:00:00'); // collected in range for an out-of-range case
        $overpaid = $this->patient('Overpaid', '0770888');
        $overpaidCase = $this->caseFor($overpaid, 10000, 1);
        DB::table('cases')->where('id', $overpaidCase)->update(['created_at' => '2026-08-10 10:00:00']);
        $this->billFor($overpaidCase, 12000, true, '2026-08-10 10:00:00');
        $otherDoctor = $this->caseFor($overpaid, 90000, 2);
        DB::table('cases')->where('id', $otherDoctor)->update(['created_at' => '2026-08-10 10:00:00']);

        $filters = ['date_from' => '2026-08-02', 'date_to' => '2026-09-01'];
        $stats = app(BillRepository::class)->getStatisticsWithFilters($filters, 15, 1);
        $this->assertSame(410000, (int) $stats['total_price']);
        $this->assertSame(82010, (int) $stats['total_paid_price']); // collected in the period
        $this->assertSame(200000, $stats['total_unpaid_price']); // 400000 - 200000, overpaid case clamped

        $this->getJson('/api/bills/patient-balances?doctor_id=1&payment_status=unpaid&case_date_from=2026-08-02&case_date_to=2026-09-01')
            ->assertOk()->assertJsonPath('summary.unpaid_amount', $stats['total_unpaid_price'])
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.unpaid_amount', 200000);

        $allTime = app(BillRepository::class)->getStatisticsWithFilters([], 15, null);
        $this->assertSame(369990, $allTime['total_unpaid_price']); // 200000 + 79990 (older) + 0 (overpaid) + 90000 (doctor 2)
        $this->assertSame(0, app(BillRepository::class)->getStatisticsWithFilters(['date_from' => '2026-09-02'], 15, 1)['total_unpaid_price']);
    }

    public function test_statistics_leave_out_payments_of_deleted_cases_only_with_balance_per_patient(): void
    {
        $patient = $this->patient('Deleted case', '0770999');
        $this->billFor($this->caseFor($patient, 100, 1), 60, true, '2026-09-01 10:00:00', ['doctor_id' => 1]);
        $deleted = $this->caseFor($patient, 500, 1);
        $this->billFor($deleted, 500, true, '2026-09-01 10:00:00', ['doctor_id' => 1]);
        DB::table('cases')->where('id', $deleted)->update(['deleted_at' => '2026-09-02 10:00:00']);

        $stats = function () {
            $stats = app(BillRepository::class)->getStatisticsWithFilters([], 15, 1);

            return [(int) $stats['total_price'], (int) $stats['total_paid_price'], $stats['total_unpaid_price']];
        };
        $this->assertSame([100, 560, 40], $stats());

        $this->setClinicSetting('balance_per_patient', true);
        $this->assertSame([100, 60, 40], $stats());
    }

    public function test_balance_per_patient_settles_a_patients_other_cases_with_the_same_doctor_only(): void
    {
        $settled = $this->patient('Paid on a free visit', '0770001');
        $this->billFor($this->caseFor($settled, 2000, 1), 1700, true, '2026-01-01 10:00:00', ['billable_type' => 'App\\Models\\CaseModel']);
        $this->billFor($this->caseFor($settled, 0, 1), 300, true, '2026-02-18 10:00:00');
        $twoDoctors = $this->patient('Overpaid doctor 1, owes doctor 2', '0770002');
        $this->billFor($this->caseFor($twoDoctors, 100, 1), 150, true, '2026-01-01 10:00:00');
        $this->caseFor($twoDoctors, 80, 2);
        $partly = $this->patient('Overpaid one of two cases', '0770003');
        $this->billFor($this->caseFor($partly, 500, 1), 100, true, '2026-01-01 10:00:00');
        $this->billFor($this->caseFor($partly, 300, 1), 350, true, '2026-01-01 10:00:00');
        $overpaid = $this->patient('Overpaid everything', '0770004');
        $this->billFor($this->caseFor($overpaid, 10, 1), 900, true, '2026-01-01 10:00:00');

        $unpaid = fn (string $query = '') => collect($this->getJson('/api/bills/patient-balances?payment_status=unpaid&sort=name'.$query)
            ->assertOk()->json('data'))->pluck('unpaid_amount', 'id')->all();
        $remaining = fn (?int $doctorId = null) => app(BillRepository::class)->getStatisticsWithFilters([], 15, $doctorId)['total_unpaid_price'];

        // Off: every case on its own
        $this->assertEqualsCanonicalizing([$settled => 300, $twoDoctors => 80, $partly => 400], $unpaid());
        $this->assertSame([780, 700, 80], [$remaining(), $remaining(1), $remaining(2)]);

        $this->setClinicSetting('balance_per_patient', true);
        $this->assertSame([$twoDoctors => 80, $partly => 350], $unpaid());
        $this->assertSame([$partly => 350], $unpaid('&doctor_id=1'));
        $this->assertSame([$twoDoctors => 80], $unpaid('&doctor_id=2'));
        $this->assertSame([430, 350, 80], [$remaining(), $remaining(1), $remaining(2)]);

        // Totals, paid amounts and the count of unpaid cases stay right per patient
        $this->getJson('/api/bills/patient-balances/'.$partly.'/bills')->assertOk()
            ->assertJsonPath('patient_balance.total_price', 800)->assertJsonPath('patient_balance.paid_amount', 450)
            ->assertJsonPath('patient_balance.unpaid_amount', 350)->assertJsonPath('patient_balance.unpaid_case_count', 1)
            ->assertJsonPath('patient_balance.case_count', 2);
        $this->getJson('/api/bills/patient-balances/'.$settled.'/bills')->assertOk()
            ->assertJsonPath('patient_balance.unpaid_amount', 0)->assertJsonPath('patient_balance.payment_status', 'paid');
        $this->getJson('/api/bills/patient-balances')->assertOk()
            ->assertJsonPath('summary.total_price', 2990)->assertJsonPath('summary.paid_amount', 3500)
            ->assertJsonPath('summary.unpaid_amount', 430)->assertJsonPath('summary.patient_count', 4);
    }

    public function test_case_bills_include_payments_migrated_from_the_old_system(): void
    {
        $case = $this->caseFor($this->patient('Migrated', '0770001'), 2000, 1);
        foreach (['App\\Models\\CaseModel', 'App\\Models\\Case', 'CaseModel', 'Case'] as $i => $type) {
            $this->billFor($case, 100 + $i, true, '2026-01-01 10:00:00', ['billable_type' => $type]);
        }
        $this->billFor($case, 999, true, '2026-01-01 10:00:00', ['billable_type' => 'App\\Models\\ClinicExpense']);
        $this->billFor($case, 999, true, '2026-01-01 10:00:00', ['deleted_at' => '2026-01-02 10:00:00']);
        $this->billFor($this->caseFor($this->patient('Other', '0770002'), 50, 1), 50, true, '2026-01-01 10:00:00');

        $this->assertSame([100, 101, 102, 103], CaseModel::with('bills')->find($case)->bills->sortBy('id')->pluck('price')->values()->all());
        $this->assertSame(406, (int) CaseModel::find($case)->bills()->sum('price'));
    }

    public function test_oldest_payment_sort_also_keeps_patients_without_payments_last(): void
    {
        $unbilled = $this->patient('Unbilled', '0770000');
        $this->caseFor($unbilled, 50);
        $older = $this->patient('Older', '0770001');
        $olderCase = $this->caseFor($older, 100);
        $this->billFor($olderCase, 100, true, '2026-09-01 10:00:00');
        $newer = $this->patient('Newer', '0770002');
        $newerCase = $this->caseFor($newer, 100);
        $this->billFor($newerCase, 100, true, '2026-09-02 10:00:00');

        $this->getJson('/api/tenant/bills/patient-balances?sort=last_payment_at')->assertOk()
            ->assertJsonPath('data.0.id', $older)
            ->assertJsonPath('data.1.id', $newer)
            ->assertJsonPath('data.2.id', $unbilled);
    }

    public function test_deleted_bills_cases_and_patients_and_non_case_bills_are_excluded(): void
    {
        $patient = $this->patient('Active', '0770001');
        $case = $this->caseFor($patient, 100);
        $this->billFor($case, 30, true, '2026-09-01 10:00:00');
        $this->billFor($case, 70, true, '2026-09-02 10:00:00', ['deleted_at' => '2026-09-03 10:00:00']);
        $this->billFor($case, 500, true, '2026-09-04 10:00:00', ['billable_type' => 'Reservation']);
        $deletedCase = $this->caseFor($patient, 200);
        $this->billFor($deletedCase, 200, true, '2026-09-01 10:00:00');
        DB::table('cases')->where('id', $deletedCase)->update(['deleted_at' => '2026-09-03 10:00:00']);
        $deletedPatient = $this->patient('Deleted', '0770002');
        $otherCase = $this->caseFor($deletedPatient, 300);
        $this->billFor($otherCase, 300, true, '2026-09-01 10:00:00');
        DB::table('patients')->where('id', $deletedPatient)->update(['deleted_at' => '2026-09-03 10:00:00']);

        $this->getJson('/api/bills/patient-balances')->assertOk()
            ->assertJsonPath('summary', ['total_price' => 100, 'paid_amount' => 30, 'unpaid_amount' => 70, 'patient_count' => 1]);
        $this->getJson('/api/bills/payments')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('summary.paid_amount', 30);
    }

    public function test_payments_include_end_date_and_filter_case_doctor_with_complete_resource(): void
    {
        $patient = $this->patient('Payment patient', '07705555555');
        $case = $this->caseFor($patient, 100, 1);
        $this->billFor($case, 10, true, '2026-09-08 23:59:59');
        $start = $this->billFor($case, 20, true, '2026-09-09 00:00:00', ['billable_type' => 'Case']);
        $end = $this->billFor($case, 30, true, '2026-09-09 23:59:59', ['doctor_id' => 2, 'billable_type' => 'App\\Models\\CaseModel']);
        $this->billFor($case, 40, true, '2026-09-10 00:00:00');
        $this->billFor($case, 50, false, '2026-09-09 12:00:00');
        $otherCase = $this->caseFor($patient, 200, 2);
        $this->billFor($otherCase, 200, true, '2026-09-09 11:00:00');

        $this->getJson('/api/bills/payments?date_from=2026-09-09&date_to=2026-09-09&doctor_id=1&search=5555555&per_page=1')
            ->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('summary', ['paid_amount' => 50, 'payment_count' => 2])
            ->assertJsonPath('data.0.id', $end)
            ->assertJsonPath('data.0.patient.name', 'Payment patient')
            ->assertJsonPath('data.0.patient.phone', '07705555555')
            ->assertJsonPath('data.0.doctor.name', 'Doctor Two')
            ->assertJsonPath('data.0.billable.category.name', 'Treatment')
            ->assertJsonPath('data.0.is_paid', true);
        $this->getJson('/api/bills/payments?date_from=2026-09-09&date_to=2026-09-09&doctor_id=1&sort=price')
            ->assertOk()->assertJsonPath('data.0.id', $start)->assertJsonPath('data.1.id', $end);
    }

    public function test_patient_history_includes_paid_and_unpaid_and_uses_case_owner_for_legacy_bills(): void
    {
        $patient = $this->patient('Patient', '0770111');
        $case = $this->caseFor($patient, 100);
        $this->billFor($case, 40, true, '2026-09-01 10:00:00', ['patient_id' => null]);
        $this->billFor($case, 60, false, '2026-09-02 10:00:00');
        $otherPatient = $this->patient('Other', '0770222');
        $otherCase = $this->caseFor($otherPatient, 50);
        $this->billFor($otherCase, 50, true, '2026-09-03 10:00:00');

        $this->getJson('/api/bills/patient-balances/'.$patient.'/bills?per_page=1&page=2')
            ->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.patient.id', $patient)->assertJsonPath('data.0.patient.name', 'Patient')
            ->assertJsonPath('data.0.is_paid', true);
        $this->getJson('/api/bills/patient-balances/'.$patient.'/bills')
            ->assertOk()->assertJsonPath('data.0.is_paid', false);
        $this->getJson('/api/bills/payments?patient_id='.$patient)
            ->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('summary.paid_amount', 40);
        $this->getJson('/api/bills/patient-balances/999/bills')->assertNotFound();
    }

    public function test_deleted_category_does_not_break_payment_history(): void
    {
        $patient = $this->patient('Patient', '0770111');
        $case = $this->caseFor($patient, 100);
        $this->billFor($case, 100, true, '2026-09-01 10:00:00');
        DB::table('case_categories')->where('id', 1)->update(['deleted_at' => '2026-09-02 10:00:00']);

        $this->getJson('/api/bills/payments')->assertOk()
            ->assertJsonPath('data.0.billable.category.id', null)
            ->assertJsonPath('data.0.billable.category.created_at', null);
    }

    public function test_history_refreshes_lifetime_patient_balance_after_payment_deletion_with_doctor_scope(): void
    {
        $patient = $this->patient('Patient', '0770111');
        $case = $this->caseFor($patient, 100, 1);
        $this->caseFor($patient, 50, 1);
        $payment = $this->billFor($case, 80, true, '2026-09-01 10:00:00');
        $otherDoctorCase = $this->caseFor($patient, 300, 2);
        $this->billFor($otherDoctorCase, 300, true, '2026-09-02 10:00:00');
        $otherPatient = $this->patient('Other', '0770222');
        $this->caseFor($otherPatient, 900, 1);
        $url = '/api/bills/patient-balances/'.$patient.'/bills?doctor_id=1&date_from=2026-09-09&search=NoMatch';

        $this->getJson($url)->assertOk()->assertJsonPath('data', [])
            ->assertJsonPath('patient_balance', [
                'id' => $patient, 'name' => 'Patient', 'phone' => '0770111', 'case_count' => 2,
                'total_price' => 150, 'paid_amount' => 80, 'unpaid_amount' => 70,
                'last_payment_at' => '2026-09-01 10:00:00', 'payment_status' => 'unpaid',
            ]);

        DB::table('bills')->where('id', $payment)->update(['deleted_at' => '2026-09-09 10:00:00']);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('patient_balance.case_count', 2)
            ->assertJsonPath('patient_balance.total_price', 150)
            ->assertJsonPath('patient_balance.paid_amount', 0)
            ->assertJsonPath('patient_balance.unpaid_amount', 150)
            ->assertJsonPath('patient_balance.last_payment_at', null);
        $this->getJson('/api/bills/patient-balances/'.$patient.'/bills?doctor_id=2')->assertOk()
            ->assertJsonPath('patient_balance.case_count', 1)
            ->assertJsonPath('patient_balance.total_price', 300)
            ->assertJsonPath('patient_balance.paid_amount', 300)
            ->assertJsonPath('patient_balance.unpaid_amount', 0)
            ->assertJsonPath('patient_balance.payment_status', 'paid');
    }

    public function test_history_returns_zero_balance_when_patient_has_no_cases_in_doctor_scope(): void
    {
        $patient = $this->patient('Patient', '0770111');
        $this->caseFor($patient, 100, 1);

        $this->getJson('/api/tenant/bills/patient-balances/'.$patient.'/bills?doctor_id=2')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('patient_balance', [
                'id' => $patient, 'name' => 'Patient', 'phone' => '0770111', 'case_count' => 0,
                'total_price' => 0, 'paid_amount' => 0, 'unpaid_amount' => 0,
                'last_payment_at' => null, 'payment_status' => 'paid',
            ]);
    }

    public function test_empty_results_have_zero_summaries(): void
    {
        $this->getJson('/api/bills/patient-balances')->assertOk()->assertJsonPath('data', [])
            ->assertJsonPath('summary', ['total_price' => 0, 'paid_amount' => 0, 'unpaid_amount' => 0, 'patient_count' => 0]);
        $this->getJson('/api/bills/payments')->assertOk()->assertJsonPath('data', [])
            ->assertJsonPath('summary', ['paid_amount' => 0, 'payment_count' => 0]);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->getJson('/api/bills/patient-balances?sort=unknown&payment_status=partial&per_page=501&page=0&doctor_id=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['sort', 'payment_status', 'per_page', 'page', 'doctor_id']);
        $this->getJson('/api/bills/payments?date_from=2026-09-10&date_to=2026-09-09&sort=-unpaid_amount')
            ->assertUnprocessable()->assertJsonValidationErrors(['date_to', 'sort']);
        $this->getJson('/api/bills/payments?date_from=2026-02-30&patient_id=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'patient_id']);
        $this->getJson('/api/bills/patient-balances?case_date_from=2026-09-10&case_date_to=2026-09-09')
            ->assertUnprocessable()->assertJsonValidationErrors(['case_date_to']);
        $this->getJson('/api/bills/patient-balances?case_date_from=2026-02-30')
            ->assertUnprocessable()->assertJsonValidationErrors(['case_date_from']);
    }

    public function test_isolated_doctor_only_gets_own_cases_whatever_doctor_is_requested(): void
    {
        $this->setClinicSetting('doctor_bills_isolation', true);
        $own = $this->patient('Own patient', '0770001');
        $this->billFor($this->caseFor($own, 100, 1), 40, true, '2026-09-01 10:00:00');
        $other = $this->patient('Other patient', '0770002');
        $this->billFor($this->caseFor($other, 500, 2), 50, true, '2026-09-02 10:00:00');

        $this->authorizeBilling(true, 'doctor');
        foreach (['', '&doctor_id=2'] as $sent) {
            $this->getJson('/api/tenant/bills/patient-balances?payment_status=unpaid&sort=-unpaid_amount'.$sent)->assertOk()
                ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $own)
                ->assertJsonPath('summary.unpaid_amount', 60);
            $this->getJson('/api/tenant/bills/payments?sort=-price'.$sent)->assertOk()
                ->assertJsonPath('pagination.total', 1)->assertJsonPath('summary.paid_amount', 40);
            $this->getJson('/api/tenant/bills/patient-balances/'.$other.'/bills?sort=-price'.$sent)->assertOk()
                ->assertJsonPath('data', [])->assertJsonPath('patient_balance.total_price', 0);
        }

        foreach (['super_admin', 'clinic_super_doctor', 'secretary'] as $role) {
            $this->authorizeBilling(true, $role);
            $this->getJson('/api/tenant/bills/patient-balances')->assertOk()->assertJsonPath('pagination.total', 2);
            $this->getJson('/api/tenant/bills/patient-balances?doctor_id=2')->assertOk()
                ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $other);
        }
    }

    public function test_doctor_sees_every_doctor_while_isolation_is_off(): void
    {
        $this->setClinicSetting('doctor_bills_isolation', false);
        $this->caseFor($this->patient('Own patient', '0770001'), 100, 1);
        $other = $this->patient('Other patient', '0770002');
        $this->caseFor($other, 500, 2);

        $this->authorizeBilling(true, 'doctor');
        $this->getJson('/api/tenant/bills/patient-balances')->assertOk()->assertJsonPath('pagination.total', 2);
        $this->getJson('/api/tenant/bills/patient-balances?doctor_id=2')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $other);
    }

    public function test_every_overview_endpoint_requires_billing_permission(): void
    {
        $this->authorizeBilling(false);
        foreach (['patient-balances', 'payments', 'patient-balances/1/bills'] as $endpoint) {
            $this->getJson('/api/bills/'.$endpoint)->assertForbidden();
            $this->getJson('/api/tenant/bills/'.$endpoint)->assertForbidden();
        }
    }

    public function test_new_routes_keep_jwt_and_tenant_header_middleware(): void
    {
        $this->withMiddleware(JwtMiddleware::class);
        foreach (['patient-balances', 'payments', 'patient-balances/1/bills'] as $endpoint) {
            $this->getJson('/api/bills/'.$endpoint)->assertUnauthorized();
        }
        $this->withMiddleware(InitializeTenancyByHeader::class);
        $this->getJson('/api/tenant/bills/patient-balances')->assertBadRequest()
            ->assertJsonPath('success', false);
    }

    private function authorizeBilling(bool $allowed, string $role = 'clinic_super_doctor'): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id' => 1, 'name' => 'Doctor One']);
        $user->shouldReceive('hasPermissionTo')->with('view-all-bills')->andReturn($allowed);
        $user->shouldReceive('hasRole')->andReturnUsing(fn ($name) => $name === $role);
        $this->actingAs($user);
    }

    private function setClinicSetting(string $key, bool $on): void
    {
        Schema::create('clinic_settings', function (Blueprint $table) {
            $table->id();
            $table->string('setting_key');
            $table->string('setting_value')->nullable();
            $table->string('setting_type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
        DB::table('clinic_settings')->insert([
            'setting_key' => $key, 'setting_value' => $on ? '1' : '0', 'setting_type' => 'boolean',
        ]);
    }

    private function patient(string $name, string $phone): int
    {
        return DB::table('patients')->insertGetId(compact('name', 'phone'));
    }

    private function caseFor(int $patientId, int $price, int $doctorId = 1): int
    {
        return DB::table('cases')->insertGetId([
            'patient_id' => $patientId, 'price' => $price, 'doctor_id' => $doctorId,
            'case_categores_id' => 1, 'status_id' => 1,
        ]);
    }

    private function billFor(int $caseId, int $price, bool $paid, string $createdAt, array $overrides = []): int
    {
        $case = DB::table('cases')->find($caseId);

        return DB::table('bills')->insertGetId(array_merge([
            'patient_id' => $case->patient_id, 'doctor_id' => $case->doctor_id,
            'billable_id' => $caseId, 'billable_type' => 'App\\Models\\Case',
            'price' => $price, 'is_paid' => $paid, 'created_at' => $createdAt,
        ], $overrides));
    }

    private function createSchema(): void
    {
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('qr_code', 50)->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('case_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('order')->nullable();
            $table->integer('item_cost')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('case_categores_id')->nullable();
            $table->unsignedBigInteger('status_id')->nullable();
            $table->bigInteger('price')->nullable();
            $table->boolean('is_paid')->default(false);
            $table->text('notes')->nullable();
            $table->string('tooth_num')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
            $table->unsignedBigInteger('billable_id');
            $table->string('billable_type');
            $table->bigInteger('price');
            $table->boolean('is_paid')->default(true);
            $table->boolean('use_credit')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('clinic_expenses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->bigInteger('quantity')->nullable();
            $table->date('date')->nullable();
            $table->decimal('price', 15, 2)->default(0);
            $table->boolean('is_paid')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        DB::table('users')->insert([['id' => 1, 'name' => 'Doctor One'], ['id' => 2, 'name' => 'Doctor Two']]);
        DB::table('case_categories')->insert(['id' => 1, 'name' => 'Treatment']);
        DB::table('statuses')->insert(['id' => 1, 'name' => 'Open']);
    }
}
