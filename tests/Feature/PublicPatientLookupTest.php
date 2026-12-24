<?php

namespace Tests\Feature;

use App\Http\Middleware\InitializeTenancyByPatientToken;
use App\Models\Tenant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Contracts\Tenant as TenantContract;
use Tests\TestCase;

class PublicPatientLookupTest extends TestCase
{
    private const URL = '/api/tenant/public/patient-lookup';

    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never touch a clinic's data.
        config([
            'database.default' => 'patient_lookup_test',
            'database.connections.patient_lookup_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
            'services.patient_lookup.tenants' => ['_internationalspecializedcenter'],
            'services.patient_lookup.key' => null,
        ]);
        DB::purge('patient_lookup_test');
        $this->createTables();
        $this->seedPatient();

        // The real middleware picks the clinic database; here the clinic is bound directly.
        $this->withoutMiddleware(InitializeTenancyByPatientToken::class);
        $this->actAsClinic('_internationalspecializedcenter');
    }

    private function actAsClinic(string $id): void
    {
        $tenant = new Tenant();
        $tenant->forceFill(['id' => $id]);
        app()->instance(TenantContract::class, $tenant);
    }

    public function test_the_card_code_and_phone_open_the_patient_file(): void
    {
        $response = $this->postJson(self::URL, ['code' => '41', 'phone_number' => '07711768035'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'smartclinic')
            ->assertJsonPath('patient.id', 41)
            ->assertJsonPath('patient.name', 'رواء علي')
            ->assertJsonPath('patient.sex', 2)
            ->assertJsonPath('patient.birth_date', '1995-03-02')
            ->assertJsonPath('cases_count', 1)
            ->assertJsonPath('cases.0.category', 'حشوة')
            ->assertJsonPath('cases.0.tooth_number', '16')
            ->assertJsonPath('cases.0.doctor', 'د. عمار')
            ->assertJsonPath('cases.0.created_at', '2026-11-20')
            ->assertJsonPath('reservations_count', 2)
            ->assertJsonPath('reservations.0.reservation_start_date', '2026-12-05')
            ->assertJsonPath('reservations.1.reservation_start_date', '2026-12-20')
            ->assertJsonPath('reservations.1.doctor', 'د. عمار');

        // Notes saved under either case alias, oldest first; another case's note stays out.
        $this->assertSame(['ألم خفيف', 'مراجعة بعد أسبوع'], collect($response->json('cases.0.sessions'))->pluck('note')->all());

        // Gallery and case photos as signed links; the profile picture stays out.
        $images = $response->json('images');
        $this->assertCount(2, $images);
        foreach ($images as $image) {
            $this->assertTrue($image['direct']);
            $this->assertStringContainsString('signature=', $image['path']);
        }
    }

    public function test_the_phone_matches_however_it_is_written(): void
    {
        foreach (['0771 176 8035', '+964 771 176 8035', '9647711768035', '07801234567'] as $phone) {
            $this->postJson(self::URL, ['code' => '41', 'phone_number' => $phone])
                ->assertOk()->assertJsonPath('patient.id', 41);
        }
    }

    public function test_the_old_systems_card_number_opens_the_patient_file(): void
    {
        // Codes are text: a leading zero or a letter is part of the number.
        foreach (['722270', '012345', 'f5379626'] as $code) {
            DB::table('patients')->where('id', 41)->update(['qr_code' => $code]);

            $this->postJson(self::URL, ['code' => $code, 'phone_number' => '07711768035'])
                ->assertOk()->assertJsonPath('patient.id', 41);
            $this->postJson(self::URL, ['code' => $code, 'phone_number' => '07700000000'])->assertNotFound();
        }

        // Cards already printed with the new id keep working.
        $this->postJson(self::URL, ['code' => '41', 'phone_number' => '07711768035'])->assertOk();
    }

    public function test_a_wrong_or_missing_detail_finds_nothing(): void
    {
        $notFound = fn (array $body) => $this->postJson(self::URL, $body)
            ->assertNotFound()->assertJsonPath('success', false)->assertJsonMissingPath('patient');

        $notFound(['code' => '41', 'phone_number' => '07700000000']); // someone else's phone
        $notFound(['code' => '42', 'phone_number' => '07711768035']); // another patient's id
        $notFound(['code' => '999', 'phone_number' => '07711768035']); // no such patient
        $notFound(['code' => '41abc', 'phone_number' => '07711768035']);
        $notFound(['code' => '41', 'phone_number' => '8035']); // too short to tell patients apart

        $this->postJson(self::URL, ['code' => '41'])->assertUnprocessable()->assertJsonValidationErrors(['phone_number']);
    }

    public function test_only_allowed_clinics_answer(): void
    {
        $this->actAsClinic('_otherclinic');

        $this->postJson(self::URL, ['code' => '41', 'phone_number' => '07711768035'])->assertNotFound();
    }

    public function test_a_configured_key_must_be_sent(): void
    {
        config(['services.patient_lookup.key' => 'site-secret']);
        $body = ['code' => '41', 'phone_number' => '07711768035'];

        $this->postJson(self::URL, $body)->assertNotFound();
        $this->postJson(self::URL, $body, ['X-Lookup-Key' => 'wrong'])->assertNotFound();
        $this->postJson(self::URL, $body, ['X-Lookup-Key' => 'site-secret'])->assertOk();
    }

    private function createTables(): void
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
            $table->integer('age')->nullable();
            $table->string('phone')->nullable();
            $table->string('phone2')->nullable();
            $table->string('qr_code', 50)->nullable();
            $table->integer('sex')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('address')->nullable();
            $table->string('systemic_conditions')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('case_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('name_en')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->unsignedBigInteger('case_categores_id')->nullable();
            $table->unsignedBigInteger('status_id')->nullable();
            $table->text('notes')->nullable();
            $table->string('tooth_num')->nullable();
            $table->dateTime('case_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('noteable_id');
            $table->string('noteable_type');
            $table->text('content');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('images', function (Blueprint $table) {
            $table->id();
            $table->string('path');
            $table->string('disk')->default('local');
            $table->string('type')->nullable();
            $table->integer('order')->default(0);
            $table->unsignedBigInteger('imageable_id');
            $table->string('imageable_type');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->date('reservation_start_date');
            $table->date('reservation_end_date')->nullable();
            $table->string('reservation_from_time')->nullable();
            $table->string('reservation_to_time')->nullable();
            $table->boolean('is_waiting')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function seedPatient(): void
    {
        $now = '2026-11-20 10:00:00';
        DB::table('users')->insert(['id' => 7, 'name' => 'د. عمار']);
        DB::table('patients')->insert([
            ['id' => 41, 'name' => 'رواء علي', 'age' => 31, 'phone' => '0771-176-8035', 'phone2' => '07801234567', 'sex' => 2, 'birth_date' => '1995-03-02', 'address' => 'بغداد', 'created_at' => $now],
            ['id' => 42, 'name' => 'مراجع آخر', 'age' => 40, 'phone' => '07700000000', 'phone2' => null, 'sex' => 1, 'birth_date' => null, 'address' => null, 'created_at' => $now],
        ]);
        DB::table('case_categories')->insert(['id' => 3, 'name' => 'حشوة']);
        DB::table('cases')->insert([
            ['id' => 11, 'patient_id' => 41, 'doctor_id' => 7, 'case_categores_id' => 3, 'tooth_num' => '16', 'case_date' => $now, 'created_at' => $now],
            ['id' => 12, 'patient_id' => 42, 'doctor_id' => 7, 'case_categores_id' => 3, 'tooth_num' => '21', 'case_date' => $now, 'created_at' => $now],
        ]);
        DB::table('notes')->insert([
            ['noteable_id' => 11, 'noteable_type' => 'App\\Models\\CaseModel', 'content' => 'مراجعة بعد أسبوع', 'created_at' => '2026-11-27 10:00:00'],
            ['noteable_id' => 11, 'noteable_type' => 'Case', 'content' => 'ألم خفيف', 'created_at' => '2026-11-20 11:00:00'],
            ['noteable_id' => 12, 'noteable_type' => 'Case', 'content' => 'ملاحظة مراجع آخر', 'created_at' => $now],
        ]);
        DB::table('images')->insert([
            ['path' => 'x/gallery.jpg', 'type' => null, 'imageable_id' => 41, 'imageable_type' => 'Patient', 'created_at' => $now],
            ['path' => 'x/xray.jpg', 'type' => 'xray', 'imageable_id' => 11, 'imageable_type' => 'Case', 'created_at' => $now],
            ['path' => 'x/profile.jpg', 'type' => 'profile', 'imageable_id' => 41, 'imageable_type' => 'Patient', 'created_at' => $now],
            ['path' => 'x/other.jpg', 'type' => null, 'imageable_id' => 12, 'imageable_type' => 'Case', 'created_at' => $now],
        ]);
        DB::table('reservations')->insert([
            ['patient_id' => 41, 'doctor_id' => 7, 'reservation_start_date' => '2026-12-20', 'reservation_from_time' => '16:00:00', 'reservation_to_time' => '16:30:00'],
            ['patient_id' => 41, 'doctor_id' => null, 'reservation_start_date' => '2026-12-05', 'reservation_from_time' => '11:00:00', 'reservation_to_time' => '11:30:00'],
            ['patient_id' => 42, 'doctor_id' => 7, 'reservation_start_date' => '2026-12-10', 'reservation_from_time' => '10:00:00', 'reservation_to_time' => '10:30:00'],
        ]);
    }
}
