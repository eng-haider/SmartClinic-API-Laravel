<?php

namespace Tests\Feature;

use App\Http\Middleware\InitializeTenancyByHeader;
use App\Http\Middleware\JwtMiddleware;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Repositories\Reports\ReportsTableRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The doctor's percentage of the price of their cases, set per doctor and shown in the doctors report. */
class DoctorShareTest extends TestCase
{
    private const ADMIN = 1;
    private const DOCTOR = 2;       // 40%
    private const OTHER_DOCTOR = 3; // no percentage
    private const PERIOD = ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never migrate or reset a clinic.
        config([
            'database.default' => 'doctor_share_test',
            'database.connections.doctor_share_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('doctor_share_test');
        // MySQL function the report uses
        DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', fn (...$values) => max($values));

        $this->createTables();
        $this->seedClinic();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->withoutMiddleware([JwtMiddleware::class, InitializeTenancyByHeader::class]);
    }

    public function test_the_report_shows_each_doctors_percentage_of_their_case_prices(): void
    {
        $report = $this->report(self::PERIOD);
        $rows = collect($report['records']->items())->keyBy('id');

        // 40% of 100,000 + 50,000, the unpaid case included; not of the deleted case, of the
        // November case, nor of the other doctor's case this doctor took a payment on
        $this->assertSame(150000, $rows[self::DOCTOR]['total_value']);
        $this->assertSame(40.0, $rows[self::DOCTOR]['profit_percentage']);
        $this->assertSame(60000, $rows[self::DOCTOR]['doctor_share']);
        $this->assertNull($rows[self::OTHER_DOCTOR]['profit_percentage']);
        $this->assertNull($rows[self::OTHER_DOCTOR]['doctor_share']);
        $this->assertSame(60000, $report['summary']['doctor_share']);

        $this->assertSame(88000, $this->report([])['summary']['doctor_share']);
        $this->assertSame(self::DOCTOR, $this->report(['sort' => '-doctor_share'])['records']->items()[0]['id']);
    }

    public function test_the_total_is_null_until_a_doctor_has_a_percentage(): void
    {
        DB::table('users')->update(['profit_percentage' => null]);
        $this->assertNull($this->report(self::PERIOD)['summary']['doctor_share']);

        DB::table('users')->where('id', self::DOCTOR)->update(['profit_percentage' => 0]);
        $this->assertSame(0, $this->report(self::PERIOD)['summary']['doctor_share']);
    }

    public function test_the_doctors_cases_add_up_to_the_share(): void
    {
        $detail = app(ReportsTableRepository::class)->getDoctorCases(self::DOCTOR, self::PERIOD);
        $shares = collect($detail['records']->items())->pluck('doctor_share', 'price');

        $this->assertSame(40.0, $detail['doctor']['profit_percentage']);
        // The 200,000 case is the other doctor's: this doctor only took a payment on it
        $this->assertEquals([100000 => 40000, 50000 => 20000, 200000 => null], $shares->all());
        $this->assertSame(60000, $shares->sum());
    }

    public function test_only_those_who_manage_doctors_see_the_percentage(): void
    {
        $this->actingAs(User::find(self::ADMIN));
        $this->assertSame(40.0, (new UserResource(User::find(self::DOCTOR)))->resolve()['profit_percentage']);

        $this->actingAs(User::find(self::OTHER_DOCTOR));
        $this->assertArrayNotHasKey('profit_percentage', (new UserResource(User::find(self::DOCTOR)))->resolve());
    }

    public function test_the_clinic_admin_sets_changes_and_clears_the_percentage(): void
    {
        $this->actingAs(User::find(self::ADMIN));

        $this->save(['profit_percentage' => 37.5])->assertOk()->assertJsonPath('data.profit_percentage', 37.5);
        // Left out (an older app version): kept as it is
        $this->save([])->assertOk()->assertJsonPath('data.profit_percentage', 37.5);
        $this->save(['profit_percentage' => null])->assertOk()->assertJsonPath('data.profit_percentage', null);

        foreach ([-1, 100.5, 'abc'] as $invalid) {
            $this->save(['profit_percentage' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('profit_percentage');
        }
        $this->assertNull(User::find(self::DOCTOR)->profit_percentage);
    }

    public function test_a_doctor_cannot_set_a_percentage(): void
    {
        $this->actingAs(User::find(self::DOCTOR));

        $this->save(['profit_percentage' => 90])->assertForbidden();
        $this->assertSame(40.0, User::find(self::DOCTOR)->profit_percentage);
    }

    private function report(array $filters): array
    {
        return app(ReportsTableRepository::class)->getDoctorsReport($filters);
    }

    private function save(array $data)
    {
        return $this->putJson('/api/tenant/doctors/' . self::DOCTOR, ['name' => 'Doctor', 'role' => 'doctor'] + $data);
    }

    private function seedClinic(): void
    {
        DB::table('users')->insert([
            ['id' => self::ADMIN, 'name' => 'Owner', 'profit_percentage' => null],
            ['id' => self::DOCTOR, 'name' => 'Doctor', 'profit_percentage' => 40],
            ['id' => self::OTHER_DOCTOR, 'name' => 'Other', 'profit_percentage' => null],
        ]);
        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'clinic_super_doctor', 'guard_name' => 'web'],
            ['id' => 2, 'name' => 'doctor', 'guard_name' => 'web'],
        ]);
        DB::table('permissions')->insert(['id' => 1, 'name' => 'edit-doctor', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['permission_id' => 1, 'role_id' => 1]);
        foreach ([self::ADMIN => 1, self::DOCTOR => 2, self::OTHER_DOCTOR => 2] as $user => $role) {
            DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => (new User())->getMorphClass(), 'model_id' => $user]);
        }

        DB::table('patients')->insert(['id' => 1, 'name' => 'Patient']);
        foreach ([
            [1, self::DOCTOR, 100000, '2026-12-05', null],
            [2, self::DOCTOR, 50000, '2026-12-10', null],
            [3, self::DOCTOR, 999000, '2026-12-11', '2026-12-12'],
            [4, self::DOCTOR, 70000, '2026-11-20', null],
            [5, self::OTHER_DOCTOR, 200000, '2026-12-15', null],
        ] as [$id, $doctor, $price, $created, $deleted]) {
            DB::table('cases')->insert([
                'id' => $id, 'patient_id' => 1, 'doctor_id' => $doctor, 'price' => $price,
                'created_at' => $created . ' 10:00:00', 'deleted_at' => $deleted,
            ]);
        }
        DB::table('bills')->insert([
            ['billable_id' => 1, 'billable_type' => 'Case', 'doctor_id' => self::DOCTOR, 'price' => 100000, 'is_paid' => true],
            ['billable_id' => 5, 'billable_type' => 'Case', 'doctor_id' => self::DOCTOR, 'price' => 30000, 'is_paid' => true],
        ]);
    }

    private function createTables(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
        // The column exactly as the clinics get it
        (require database_path('migrations/tenant/2026_12_24_000003_add_profit_percentage_to_users_table.php'))->up();

        foreach (['roles', 'permissions'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();
            });
        }
        foreach (['roles' => 'role_id', 'permissions' => 'permission_id'] as $name => $key) {
            Schema::create('model_has_' . $name, function (Blueprint $table) use ($key) {
                $table->unsignedBigInteger($key);
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
            });
        }
        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('doctor_id');
            $table->unsignedBigInteger('case_categores_id')->nullable();
            $table->unsignedBigInteger('status_id')->nullable();
            $table->integer('price')->nullable();
            $table->string('tooth_num')->nullable();
            $table->date('case_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('billable_id');
            $table->string('billable_type');
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->integer('price');
            $table->boolean('is_paid');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->dateTime('reservation_start_date')->nullable();
            $table->softDeletes();
        });
        Schema::create('clinic_settings', function (Blueprint $table) {
            $table->id();
            $table->string('setting_key');
            $table->text('setting_value')->nullable();
            $table->string('setting_type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }
}
