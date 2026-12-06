<?php

namespace Tests\Feature;

use App\Events\CaseCompleted;
use App\Events\CaseCreated;
use App\Http\Controllers\ActivityLogController;
use App\Models\Bill;
use App\Models\CaseModel;
use App\Models\Note;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Activity Log page's API: owner only, readable entries, filters.
 */
class ActivityLogPageTest extends TestCase
{
    private const OWNER = 1;
    private const DOCTOR = 2;
    private const SECRETARY = 3;

    private Patient $patient;
    private Bill $bill;

    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never migrate or reset a clinic.
        config([
            'database.default' => 'activity_log_page_test',
            'database.connections.activity_log_page_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
        ]);
        DB::purge('activity_log_page_test');
        $this->createSchema();

        // Case automations (messages to patients) are not part of this test
        Event::fake([CaseCreated::class, CaseCompleted::class]);

        Route::get('/_test/activity-logs', [ActivityLogController::class, 'index']);
        Route::get('/_test/activity-logs/options', [ActivityLogController::class, 'options']);

        // The secretary records a patient, a case, a payment and a note; the doctor
        // then corrects the payment and moves the case to another doctor
        $this->actingAs(User::find(self::SECRETARY));
        $this->patient = Patient::create(['name' => 'Zainab Ali']);
        $case = CaseModel::create(['patient_id' => $this->patient->id, 'doctor_id' => self::DOCTOR, 'case_categores_id' => 1, 'status_id' => 2, 'price' => 500]);
        $this->bill = Bill::create(['patient_id' => $this->patient->id, 'billable_id' => $case->id, 'billable_type' => CaseModel::class, 'price' => 100]);
        Note::create(['noteable_id' => $case->id, 'noteable_type' => CaseModel::class, 'content' => 'Filling done', 'created_by' => self::SECRETARY]);

        $this->actingAs(User::find(self::DOCTOR));
        $this->bill->update(['price' => 150]);
        $case->update(['doctor_id' => self::OWNER, 'status_id' => 3]);

        // Someone else's patient, which the patient filter must leave out
        $this->actingAs(User::find(self::OWNER));
        Patient::create(['name' => 'Other patient']);

        // The app always sends the screen's language (the test client would send English)
        $this->withHeader('Accept-Language', 'ar');
    }

    public function test_only_the_clinic_owner_can_read_the_log(): void
    {
        $this->getJson('/_test/activity-logs')->assertOk();
        $this->getJson('/_test/activity-logs/options')->assertOk();

        foreach ([self::DOCTOR, self::SECRETARY] as $staff) {
            $this->actingAs(User::find($staff));
            $this->getJson('/_test/activity-logs')->assertForbidden();
            $this->getJson('/_test/activity-logs/options')->assertForbidden();
        }
    }

    public function test_entries_say_who_changed_what_in_readable_words(): void
    {
        $response = $this->getJson('/_test/activity-logs?per_page=50')->assertOk();
        $entries = collect($response->json('data'));

        // Newest first: the other patient, then the doctor's case change
        $this->assertSame('patients', $entries[0]['type']);
        $caseChange = $entries[1];
        $this->assertSame('cases', $caseChange['type']);
        $this->assertSame('updated', $caseChange['event']);
        $this->assertSame('Dr. Ahmed', $caseChange['causer']['name']);
        $this->assertSame(['id' => $this->patient->id, 'name' => 'Zainab Ali'], $caseChange['patient']);
        $this->assertSame('حشوة — Zainab Ali', $caseChange['subject']['label']);

        $changes = collect($caseChange['changes'])->keyBy('field');
        $this->assertSame('Dr. Ahmed', $changes['doctor_id']['old_display']);
        $this->assertSame('Owner', $changes['doctor_id']['new_display']);
        $this->assertSame('قيد التنفيذ', $changes['status_id']['old_display']);
        $this->assertSame('مكتمل', $changes['status_id']['new_display']);

        $payment = $entries->first(fn ($e) => $e['type'] === 'bills' && $e['event'] === 'updated');
        $this->assertSame([['field' => 'price', 'old' => 100, 'new' => 150]], $payment['changes']);
        $this->assertSame('150 — Zainab Ali', $payment['subject']['label']);

        // A created record lists what it holds, not empty fields
        $created = $entries->first(fn ($e) => $e['type'] === 'patients' && $e['event'] === 'created' && $e['subject']['id'] === $this->patient->id);
        $this->assertSame('Front desk', $created['causer']['name']);
        $this->assertNotContains('deleted_at', collect($created['changes'])->pluck('field'));
        $this->assertSame('********', collect($created['changes'])->firstWhere('field', 'public_token')['new']);

        // The note hangs off the case, so it still names the patient, also on a
        // page where nothing else mentions that patient
        $note = $entries->firstWhere('type', 'notes');
        $this->assertSame('Zainab Ali', $note['patient']['name']);
        $this->assertSame('Filling done', $note['subject']['label']);
        $onlyNotes = $this->getJson('/_test/activity-logs?type=notes')->json('data');
        $this->assertSame(['id' => $this->patient->id, 'name' => 'Zainab Ali'], $onlyNotes[0]['patient']);

        // English screens get English category and status names
        $english = $this->withHeader('Accept-Language', 'en')->getJson('/_test/activity-logs?type=cases&event=updated')->json('data.0');
        $this->assertSame('Filling — Zainab Ali', $english['subject']['label']);
        $this->assertSame('Completed', collect($english['changes'])->firstWhere('field', 'status_id')['new_display']);
    }

    public function test_filters_narrow_the_log(): void
    {
        $patientEntries = collect($this->getJson("/_test/activity-logs?patient_id={$this->patient->id}")->json('data'));
        $this->assertEqualsCanonicalizing(['patients', 'cases', 'bills', 'notes', 'bills', 'cases'], $patientEntries->pluck('type')->all());

        $byDoctor = collect($this->getJson('/_test/activity-logs?causer_id=' . self::DOCTOR)->json('data'));
        $this->assertEqualsCanonicalizing(['bills', 'cases'], $byDoctor->pluck('type')->all());

        $paymentChanges = $this->getJson('/_test/activity-logs?type=bills&event=updated')->json('data');
        $this->assertCount(1, $paymentChanges);

        $history = $this->getJson('/_test/activity-logs?subject_type=App%5CModels%5CBill&subject_id=' . $this->bill->id)->json('data');
        $this->assertSame(['updated', 'created'], array_column($history, 'event'));

        $this->assertSame([], $this->getJson('/_test/activity-logs?date_from=2000-01-01&date_to=2000-01-02')->json('data'));
    }

    public function test_deleted_records_stay_readable(): void
    {
        $this->bill->delete();

        $deleted = $this->getJson('/_test/activity-logs?type=bills&event=deleted')->json('data.0');
        $this->assertSame('Owner', $deleted['causer']['name']);
        $this->assertTrue($deleted['subject']['deleted']);
        $this->assertSame('150 — Zainab Ali', $deleted['subject']['label']);
        $this->assertSame(150, collect($deleted['changes'])->firstWhere('field', 'price')['old']);
    }

    public function test_the_options_list_staff_and_logged_types(): void
    {
        $options = $this->getJson('/_test/activity-logs/options')->json('data');

        $this->assertSame(['Dr. Ahmed', 'Front desk', 'Owner'], array_column($options['users'], 'name'));
        $this->assertEqualsCanonicalizing(['bills', 'cases', 'notes', 'patients'], $options['types']);
    }

    public function test_a_clinic_not_migrated_yet_gets_an_empty_log(): void
    {
        Schema::drop('activity_log');

        $this->getJson('/_test/activity-logs')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('ready', false);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('public_token')->nullable();
            $table->boolean('is_public_profile_enabled')->nullable();
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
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
        Schema::create('statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar');
            $table->string('name_en');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->unsignedBigInteger('case_categores_id')->nullable();
            $table->unsignedBigInteger('status_id')->nullable();
            $table->bigInteger('price')->nullable();
            $table->boolean('is_paid')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->unsignedBigInteger('billable_id');
            $table->string('billable_type');
            $table->bigInteger('price');
            $table->boolean('is_paid')->default(true);
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->string('noteable_type');
            $table->unsignedBigInteger('noteable_id');
            $table->text('content');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        foreach (['reservations', 'recipes'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('patient_id')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }
        Schema::create('images', function (Blueprint $table) {
            $table->id();
            $table->string('imageable_type');
            $table->unsignedBigInteger('imageable_id');
            $table->softDeletes();
            $table->timestamps();
        });

        (require database_path('migrations/tenant/2026_12_06_000001_create_activity_log_table.php'))->up();

        // Staff, inserted directly so they are not part of the log
        DB::table('users')->insert([
            ['id' => self::OWNER, 'name' => 'Owner'],
            ['id' => self::DOCTOR, 'name' => 'Dr. Ahmed'],
            ['id' => self::SECRETARY, 'name' => 'Front desk'],
        ]);
        $guard = config('auth.defaults.guard');
        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'clinic_super_doctor', 'guard_name' => $guard],
            ['id' => 2, 'name' => 'doctor', 'guard_name' => $guard],
            ['id' => 3, 'name' => 'secretary', 'guard_name' => $guard],
        ]);
        $type = (new User)->getMorphClass();
        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => $type, 'model_id' => self::OWNER],
            ['role_id' => 2, 'model_type' => $type, 'model_id' => self::DOCTOR],
            ['role_id' => 3, 'model_type' => $type, 'model_id' => self::SECRETARY],
        ]);
        DB::table('case_categories')->insert(['id' => 1, 'name' => 'حشوة', 'name_ar' => 'حشوة', 'name_en' => 'Filling']);
        DB::table('statuses')->insert([
            ['id' => 2, 'name_ar' => 'قيد التنفيذ', 'name_en' => 'In Progress'],
            ['id' => 3, 'name_ar' => 'مكتمل', 'name_en' => 'Completed'],
        ]);
    }
}
