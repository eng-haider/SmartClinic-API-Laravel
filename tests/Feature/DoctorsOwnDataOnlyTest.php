<?php

namespace Tests\Feature;

use App\Http\Middleware\InitializeTenancyByHeader;
use App\Http\Middleware\JwtMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * doctors_own_data_only: while on, a doctor gets only their own cases, the payments
 * on them and their own expenses, and only clinic admins may switch it.
 */
class DoctorsOwnDataOnlyTest extends TestCase
{
    private const ADMIN = 1;
    private const DOCTOR = 2;
    private const OTHER_DOCTOR = 3;
    private const SECRETARY = 4;

    private const KEY = 'doctors_own_data_only';

    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never migrate or reset a clinic.
        config([
            'database.default' => 'own_data_test',
            'database.connections.own_data_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
        ]);
        DB::purge('own_data_test');
        $this->createSchema();
        $this->seedClinic();
        $this->withoutMiddleware([JwtMiddleware::class, InitializeTenancyByHeader::class]);
    }

    public function test_while_off_a_doctor_with_clinic_permissions_sees_the_whole_clinic(): void
    {
        $this->actAs(self::DOCTOR, 'doctor');

        $this->getJson('/api/cases?filter[patient_id]=1')->assertOk()->assertJsonPath('pagination.total', 2);
        $this->getJson('/api/bills/patient/1')->assertOk()->assertJsonPath('pagination.total', 3);
        $this->getJson('/api/clinic-expenses')->assertOk()->assertJsonPath('pagination.total', 2);
    }

    public function test_while_on_a_doctor_sees_only_their_own_cases(): void
    {
        $this->turnOn();
        $this->actAs(self::DOCTOR, 'doctor');

        $this->getJson('/api/cases?filter[patient_id]=1')->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', 10);
        $this->getJson('/api/cases/11')->assertNotFound();
        $this->deleteJson('/api/cases/11')->assertNotFound();
        $this->assertNull(DB::table('cases')->where('id', 11)->value('deleted_at'));
    }

    public function test_while_on_the_patient_page_gets_every_payment_on_the_doctors_cases_only(): void
    {
        $this->turnOn();
        $this->actAs(self::DOCTOR, 'doctor');

        // The secretary's payment on the doctor's case is in, the other doctor's case is out
        $ids = collect($this->getJson('/api/bills/patient/1')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame([100, 101], $ids);
    }

    public function test_while_on_a_doctor_sees_only_their_own_expenses(): void
    {
        $this->turnOn();
        $this->actAs(self::DOCTOR, 'doctor');

        $this->getJson('/api/clinic-expenses')->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', 20)
            ->assertJsonPath('summary.total_expenses_amount', 5000);
        $this->getJson('/api/clinic-expenses-summary?from=2026-12-01&to=2026-12-31')->assertOk()
            ->assertJsonPath('data.total', 5000);
        $this->getJson('/api/clinic-expenses/21')->assertNotFound();
        $this->patchJson('/api/clinic-expenses/21/mark-paid')->assertNotFound();
        $this->assertSame(0, DB::table('bills')->where('billable_id', 21)->count());
    }

    public function test_admins_and_secretaries_are_never_limited(): void
    {
        $this->turnOn();

        foreach ([[self::ADMIN, 'clinic_super_doctor'], [self::SECRETARY, 'secretary']] as [$id, $role]) {
            $this->actAs($id, $role);
            $this->getJson('/api/cases?filter[patient_id]=1')->assertOk()->assertJsonPath('pagination.total', 2);
            $this->getJson('/api/clinic-expenses')->assertOk()->assertJsonPath('pagination.total', 2);
        }
    }

    public function test_only_clinic_admins_can_switch_it(): void
    {
        foreach ([[self::DOCTOR, 'doctor'], [self::SECRETARY, 'secretary']] as [$id, $role]) {
            $this->actAs($id, $role);
            $this->putJson('/api/clinic-settings/'.self::KEY, ['setting_value' => '1'])->assertForbidden();
            // The Settings page saves every setting at once: the rest is saved, this one left out
            $this->postJson('/api/clinic-settings/bulk-update', ['settings' => [
                ['key' => self::KEY, 'value' => '1', 'type' => 'boolean'],
                ['key' => 'show_rx_id', 'value' => '0', 'type' => 'boolean'],
            ]])->assertOk();
            $this->assertSame('0', DB::table('clinic_settings')->where('setting_key', self::KEY)->value('setting_value'));
            $this->assertSame('0', DB::table('clinic_settings')->where('setting_key', 'show_rx_id')->value('setting_value'));
        }

        $this->actAs(self::ADMIN, 'clinic_super_doctor');
        $this->postJson('/api/clinic-settings/bulk-update', ['settings' => [
            ['key' => self::KEY, 'value' => '1', 'type' => 'boolean'],
        ]])->assertOk();
        $this->assertSame('1', DB::table('clinic_settings')->where('setting_key', self::KEY)->value('setting_value'));
    }

    public function test_the_migration_adds_the_setting_off_and_keeps_a_value_already_set(): void
    {
        $migration = require base_path('database/migrations/tenant/2026_12_19_000001_add_doctors_own_data_only_setting.php');

        DB::table('clinic_settings')->where('setting_key', self::KEY)->delete();
        $migration->up();
        $this->assertSame('0', DB::table('clinic_settings')->where('setting_key', self::KEY)->value('setting_value'));

        $this->turnOn();
        $migration->up();
        $this->assertSame('1', DB::table('clinic_settings')->where('setting_key', self::KEY)->value('setting_value'));
    }

    private function turnOn(): void
    {
        DB::table('clinic_settings')->where('setting_key', self::KEY)->update(['setting_value' => '1']);
    }

    /**
     * A user with one role and every permission, as a clinic may grant a doctor.
     */
    private function actAs(int $id, string $role): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id' => $id, 'name' => $role]);
        $user->shouldReceive('hasRole')->andReturnUsing(fn ($roles) => in_array($role, Arr::wrap($roles), true));
        $user->shouldReceive('hasAnyRole')->andReturnUsing(fn (...$roles) => in_array($role, Arr::flatten($roles), true));
        $user->shouldReceive('getRoleNames')->andReturn(collect([$role]));
        $user->shouldReceive('hasPermissionTo')->andReturn(true);
        $user->shouldReceive('checkPermissionTo')->andReturn(true);
        $this->actingAs($user);
    }

    private function seedClinic(): void
    {
        foreach ([self::ADMIN => 'Admin', self::DOCTOR => 'Doctor', self::OTHER_DOCTOR => 'Other doctor', self::SECRETARY => 'Secretary'] as $id => $name) {
            DB::table('users')->insert(['id' => $id, 'name' => $name]);
        }
        DB::table('statuses')->insert(['id' => 2, 'name' => 'Open']);
        DB::table('patients')->insert(['id' => 1, 'name' => 'Patient', 'phone' => '0770001']);
        DB::table('case_categories')->insert(['id' => 1, 'name' => 'Filling', 'category_type' => 'dental']);
        DB::table('cases')->insert([
            ['id' => 10, 'patient_id' => 1, 'doctor_id' => self::DOCTOR, 'case_categores_id' => 1, 'status_id' => 2, 'price' => 300, 'created_at' => '2026-12-01 10:00:00'],
            ['id' => 11, 'patient_id' => 1, 'doctor_id' => self::OTHER_DOCTOR, 'case_categores_id' => 1, 'status_id' => 2, 'price' => 500, 'created_at' => '2026-12-02 10:00:00'],
        ]);
        DB::table('bills')->insert([
            // On the doctor's case: by the doctor and by the secretary
            ['id' => 100, 'patient_id' => 1, 'doctor_id' => self::DOCTOR, 'billable_id' => 10, 'billable_type' => 'App\\Models\\CaseModel', 'price' => 100, 'created_at' => '2026-12-01 11:00:00'],
            ['id' => 101, 'patient_id' => 1, 'doctor_id' => self::SECRETARY, 'billable_id' => 10, 'billable_type' => 'App\\Models\\CaseModel', 'price' => 50, 'created_at' => '2026-12-03 11:00:00'],
            // On the other doctor's case, added by the doctor
            ['id' => 102, 'patient_id' => 1, 'doctor_id' => self::DOCTOR, 'billable_id' => 11, 'billable_type' => 'App\\Models\\CaseModel', 'price' => 200, 'created_at' => '2026-12-02 11:00:00'],
        ]);
        DB::table('clinic_expenses')->insert([
            ['id' => 20, 'name' => 'Gloves', 'doctor_id' => self::DOCTOR, 'quantity' => 1, 'price' => 5000, 'date' => '2026-12-05'],
            ['id' => 21, 'name' => 'Rent', 'doctor_id' => self::OTHER_DOCTOR, 'quantity' => 1, 'price' => 900000, 'date' => '2026-12-06'],
        ]);
        DB::table('clinic_settings')->insert([
            ['setting_key' => self::KEY, 'setting_value' => '0', 'setting_type' => 'boolean', 'is_active' => true],
            ['setting_key' => 'show_rx_id', 'setting_value' => '1', 'setting_type' => 'boolean', 'is_active' => true],
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('case_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('category_type')->nullable();
            $table->boolean('is_orthodontic')->default(false);
            $table->boolean('is_implant')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('department_id')->nullable();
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
            $table->bigInteger('item_cost')->nullable();
            $table->boolean('is_paid')->default(false);
            $table->text('notes')->nullable();
            $table->string('tooth_num')->nullable();
            $table->text('root_stuffing')->nullable();
            $table->dateTime('case_date')->nullable();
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
            $table->dateTime('bill_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('clinic_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('clinic_expense_category_id')->nullable();
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
            $table->bigInteger('quantity')->nullable();
            $table->date('date')->nullable();
            $table->decimal('price', 15, 2)->default(0);
            $table->boolean('is_paid')->default(false);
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
