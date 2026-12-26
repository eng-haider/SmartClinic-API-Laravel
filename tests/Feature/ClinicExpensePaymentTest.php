<?php

namespace Tests\Feature;

use App\Http\Middleware\InitializeTenancyByHeader;
use App\Http\Middleware\JwtMiddleware;
use App\Models\ClinicExpense;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * An expense is paid only as far as its payments go, and belongs to no doctor.
 */
class ClinicExpensePaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never migrate or reset a clinic.
        config([
            'database.default' => 'expense_test',
            'database.connections.expense_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('expense_test');
        $this->createSchema();
        $this->withoutMiddleware([JwtMiddleware::class, InitializeTenancyByHeader::class]);
        $this->actAs('clinic_super_doctor');
    }

    public function test_a_new_expense_is_unpaid_and_has_no_doctor(): void
    {
        $this->addExpense(['quantity' => 2, 'price' => 5000, 'is_paid' => false, 'doctor_id' => 1])
            ->assertJsonPath('data.is_paid', false)
            ->assertJsonPath('data.doctor_id', null);

        $this->assertSummary(paid: 0, unpaid: 10000, paidCount: 0, unpaidCount: 1);
    }

    public function test_an_expense_marked_paid_is_paid_and_can_be_unpaid_again(): void
    {
        $id = $this->addExpense(['price' => 5000, 'is_paid' => true])->assertJsonPath('data.is_paid', true)->json('data.id');
        $this->assertSummary(paid: 5000, unpaid: 0, paidCount: 1, unpaidCount: 0);

        $this->putJson("/api/clinic-expenses/$id", ['is_paid' => false])->assertOk()->assertJsonPath('data.is_paid', false);
        $this->assertSummary(paid: 0, unpaid: 5000, paidCount: 0, unpaidCount: 1);
    }

    public function test_an_old_expense_flagged_paid_without_payments_is_unpaid_and_can_be_settled(): void
    {
        $this->oldExpense();
        $this->assertSummary(paid: 0, unpaid: 7000, paidCount: 0, unpaidCount: 1);
        $this->getJson('/api/clinic-expenses?filter[is_paid]=0')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/clinic-expenses?filter[is_paid]=1')->assertOk()->assertJsonPath('pagination.total', 0);

        $result = app(\App\Repositories\ClinicExpenseRepository::class)->bulkMarkAsPaidByDateRange('2026-12-01', '2026-12-31', 1);
        $this->assertSame(1, $result['marked']);
        $this->assertSummary(paid: 7000, unpaid: 0, paidCount: 1, unpaidCount: 0);
    }

    public function test_a_partial_payment_is_split_and_survives_an_edit(): void
    {
        $id = $this->oldExpense();
        ClinicExpense::find($id)->bills()->create(['price' => 3000]);
        $this->assertSummary(paid: 3000, unpaid: 4000, paidCount: 0, unpaidCount: 1);

        $this->putJson("/api/clinic-expenses/$id", ['name' => 'New name', 'is_paid' => false])->assertOk();
        $this->assertSummary(paid: 3000, unpaid: 4000, paidCount: 0, unpaidCount: 1);
        // Whose expense it is stays as it was
        $this->assertEquals(9, DB::table('clinic_expenses')->where('id', $id)->value('doctor_id'));
    }

    public function test_a_doctor_limited_to_their_own_data_still_sees_the_expense_they_add(): void
    {
        DB::table('clinic_settings')->insert(['setting_key' => 'doctors_own_data_only', 'setting_value' => '1', 'setting_type' => 'boolean']);
        $this->actAs('doctor');

        $this->addExpense(['price' => 100, 'doctor_id' => 9])->assertJsonPath('data.doctor_id', 1);
        $this->getJson('/api/clinic-expenses')->assertOk()->assertJsonPath('pagination.total', 1);
    }

    private function addExpense(array $data)
    {
        return $this->postJson('/api/clinic-expenses', $data + [
            'name' => 'Gloves', 'quantity' => 1, 'date' => '2026-12-05', 'clinic_expense_category_id' => 1,
        ])->assertCreated();
    }

    /** As the API used to save them: flagged paid, no payment, no quantity. */
    private function oldExpense(): int
    {
        return DB::table('clinic_expenses')->insertGetId([
            'name' => 'Rent', 'price' => 7000, 'is_paid' => true, 'doctor_id' => 9, 'date' => '2026-12-06', 'clinic_expense_category_id' => 1,
        ]);
    }

    /** The list's summary and the category's totals must agree. */
    private function assertSummary(int $paid, int $unpaid, int $paidCount, int $unpaidCount): void
    {
        $list = $this->getJson('/api/clinic-expenses?include=bills&sort=-date')->assertOk()->json('summary');
        $category = $this->getJson('/api/clinic-expense-categories')->assertOk()->json('data.0');
        foreach ([$list, $category] as $totals) {
            $this->assertEquals(
                [$paid + $unpaid, $paid, $unpaid, $paidCount, $unpaidCount],
                [$totals['total_expenses_amount'], $totals['total_paid_amount'], $totals['total_unpaid_amount'], $totals['paid_expenses_count'], $totals['unpaid_expenses_count']]
            );
        }
    }

    private function actAs(string $role): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id' => 1, 'name' => $role]);
        $user->shouldReceive('hasRole')->andReturnUsing(fn ($roles) => in_array($role, Arr::wrap($roles), true));
        $user->shouldReceive('hasAnyRole')->andReturnUsing(fn (...$roles) => in_array($role, Arr::flatten($roles), true));
        $user->shouldReceive('getRoleNames')->andReturn(collect([$role]));
        $user->shouldReceive('hasPermissionTo')->andReturn(true);
        $user->shouldReceive('checkPermissionTo')->andReturn(true);
        $this->actingAs($user);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        DB::table('users')->insert([['id' => 1, 'name' => 'User'], ['id' => 9, 'name' => 'Doctor']]);
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('clinic_expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        DB::table('clinic_expense_categories')->insert(['id' => 1, 'name' => 'Supplies']);
        Schema::create('clinic_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->bigInteger('quantity')->nullable();
            $table->unsignedBigInteger('clinic_expense_category_id')->nullable();
            $table->date('date');
            $table->decimal('price', 15, 2);
            $table->boolean('is_paid')->default(true); // as in the tenant migration
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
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
            $table->boolean('use_credit')->default(false);
            $table->dateTime('bill_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('clinic_settings', function (Blueprint $table) {
            $table->id();
            $table->string('setting_key')->unique();
            $table->text('setting_value')->nullable();
            $table->string('setting_type')->default('string');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
    }
}
