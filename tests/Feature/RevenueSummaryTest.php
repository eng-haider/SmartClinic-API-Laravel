<?php

namespace Tests\Feature;

use App\Models\User;
use App\Repositories\Reports\ReportsRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class RevenueSummaryTest extends TestCase
{
    private const PERIOD = 'date_from=2026-01-01&date_to=2026-12-24';

    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never touch a clinic's data.
        config([
            'database.default' => 'revenue_test',
            'database.connections.revenue_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('revenue_test');
        // MySQL functions the reports use
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('GREATEST', fn (...$values) => max($values));
        $pdo->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => date(strtr($format, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd']), strtotime($date)));

        $this->createTables();
        $this->seedBills();

        $this->withoutMiddleware();
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id' => 1, 'name' => 'Owner']);
        $user->shouldReceive('hasAnyRole')->andReturn(true);
        $this->actingAs($user);
    }

    public function test_the_collected_total_is_the_sum_of_the_listed_payments(): void
    {
        $this->getJson('/api/tenant/reports/revenue/payments?' . self::PERIOD)->assertOk()
            ->assertJsonPath('summary.payment_count', 2)
            ->assertJsonPath('summary.paid_amount', 125);

        // Not the paid expense, nor the payments of the deleted case and patient
        $this->getJson('/api/tenant/reports/financial/bills/summary?' . self::PERIOD)->assertOk()
            ->assertJsonPath('data.total_revenue', 125)
            ->assertJsonPath('data.paid_bills', 2)
            ->assertJsonPath('data.unpaid_bills', 1)
            ->assertJsonPath('data.total_outstanding', 30);

        $trend = $this->getJson('/api/tenant/reports/financial/revenue/trend?listed_only=1&' . self::PERIOD)->assertOk();
        $this->assertEquals(125, collect($trend->json('data'))->sum('total'));
    }

    public function test_dashboard_income_leaves_out_expenses_but_keeps_all_the_money_collected(): void
    {
        $reports = app(ReportsRepository::class);
        $period = [null, '2026-01-01', '2026-12-24'];

        // Payments of a deleted case stay counted: the clinic did collect them
        $this->assertSame(640, $reports->getBillsSummary(...$period)['total_revenue']);
        $this->assertSame(640, $reports->getRevenueByDateRange(...$period));
        $this->assertEquals(640, collect($reports->getRevenueTrend(null, 'month', '2026-01-01', '2026-12-24'))->sum('total'));
        $this->assertSame([5, 4], [
            $reports->getBillsSummary(...$period)['total_bills'],
            $reports->getBillsByPaymentStatus(...$period)[0]['count'],
        ]);
    }

    private function seedBills(): void
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Doctor']);
        DB::table('patients')->insert([['id' => 1, 'name' => 'A', 'deleted_at' => null], ['id' => 2, 'name' => 'B', 'deleted_at' => '2026-06-01 00:00:00']]);
        DB::table('cases')->insert([
            ['id' => 1, 'patient_id' => 1, 'price' => 200, 'deleted_at' => null],
            ['id' => 2, 'patient_id' => 1, 'price' => 500, 'deleted_at' => '2026-06-01 00:00:00'],
            ['id' => 3, 'patient_id' => 2, 'price' => 15, 'deleted_at' => null],
        ]);
        $bill = fn (int $id, string $type, int $price, bool $paid = true) => [
            'billable_id' => $id, 'billable_type' => $type, 'price' => $price, 'is_paid' => $paid,
            'doctor_id' => 1, 'bill_date' => '2026-05-10 12:00:00', 'created_at' => '2026-05-10 12:00:00',
        ];
        DB::table('bills')->insert([
            $bill(1, 'App\\Models\\Case', 100),
            $bill(1, 'App\\Models\\CaseModel', 25),
            $bill(1, 'Case', 30, false),
            $bill(2, 'App\\Models\\Case', 500),
            $bill(3, 'App\\Models\\Case', 15),
            $bill(1, 'App\\Models\\ClinicExpense', 15500000),
        ]);
    }

    private function createTables(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->softDeletes();
        });
        Schema::create('case_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('case_categores_id')->nullable();
            $table->integer('price');
            $table->softDeletes();
        });
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('billable_id');
            $table->string('billable_type');
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->integer('price');
            $table->boolean('is_paid');
            $table->dateTime('bill_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
}
