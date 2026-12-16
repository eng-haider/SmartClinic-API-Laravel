<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePlannerToken;
use App\Http\Middleware\InitializeTenancyByHeader;
use App\Models\ImagingStudy;
use App\Models\Patient;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PatientMergeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Orthodontics\DicomFixture;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * 3D Imaging through the real routes, with real tokens and permissions: scans of a
 * patient, the planner's single-use link, and tenant isolation. Each clinic is its
 * own in-memory database and the DICOM files are synthetic (DicomFixture).
 */
class ImagingStudyTest extends TestCase
{
    private const ALL = ['view-clinic-patients', 'view-images', 'create-image', 'edit-image', 'delete-image'];
    private const SETTING = 'database/migrations/tenant/2026_12_16_000001_add_enable_3d_imaging_setting.php';
    private const TABLE = 'database/migrations/tenant/2026_12_16_000002_create_imaging_studies_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 4), 'services.planner.url' => 'https://planner.test']);
        $this->withoutMiddleware([InitializeTenancyByHeader::class]);
        Storage::fake('local');

        foreach (['clinic_b', 'clinic_a'] as $clinic) {
            config(["database.connections.$clinic" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($clinic);
            $this->useClinic($clinic);
            $this->createSchema();
            DB::table('clinic_settings')->where('setting_key', 'enable_3d_imaging')->update(['setting_value' => '1']);
            DB::table('patients')->insert([['id' => 1, 'name' => "Anon 1 $clinic"], ['id' => 2, 'name' => "Anon 2 $clinic"]]);
            $this->staff(self::ALL);
        }
    }

    protected function tearDown(): void
    {
        tenancy()->initialized = false;
        tenancy()->tenant = null;
        parent::tearDown();
    }

    // ---- feature toggle ---------------------------------------------------------

    public function test_the_feature_is_off_by_default_and_then_refuses_everything(): void
    {
        $study = $this->scan();
        $session = $this->sessionToken($study);

        DB::table('clinic_settings')->where('setting_key', 'enable_3d_imaging')->delete();
        $this->getJson('/api/tenant/patients/1/imaging-studies', $this->auth())->assertForbidden()->assertJsonPath('code', 'imaging_disabled');

        (require base_path(self::SETTING))->up();
        $this->assertSame('0', DB::table('clinic_settings')->where('setting_key', 'enable_3d_imaging')->value('setting_value'));
        $this->getJson('/api/tenant/patients/1/imaging-studies', $this->auth())->assertForbidden();
        $this->postJson("/api/tenant/patients/1/imaging-studies/$study/launch", [], $this->auth())->assertForbidden();

        // A planner that is already open stops too
        $this->getJson('/api/tenant/planner/study', $this->bearer($session))->assertForbidden()->assertJsonPath('code', 'imaging_disabled');
        $this->getJson('/api/tenant/planner/study/files', $this->bearer($session))->assertForbidden();
    }

    public function test_migrations_can_run_again_without_changing_the_setting(): void
    {
        (require base_path(self::SETTING))->up();
        (require base_path(self::TABLE))->up();

        $this->assertSame('1', DB::table('clinic_settings')->where('setting_key', 'enable_3d_imaging')->value('setting_value'));
    }

    // ---- uploading --------------------------------------------------------------

    public function test_a_patient_can_have_several_scans_stored_on_the_private_disk(): void
    {
        $first = $this->scan('1.2.3.100', 'Before');
        $second = $this->scan('1.2.3.200', 'After');

        $this->getJson('/api/tenant/patients/1/imaging-studies', $this->auth())->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('data.1.name', 'Before')
            ->assertJsonPath('data.1.status', 'ready')
            ->assertJsonPath('data.1.files_count', 3)
            ->assertJsonPath('data.1.modality', 'CT')
            ->assertJsonPath('data.1.study_date', '2026-11-01')
            ->assertJsonPath('data.1.has_plan', false)
            ->assertJsonMissingPath('data.1.plan');
        $this->getJson('/api/tenant/patients/2/imaging-studies', $this->auth())->assertOk()->assertJsonCount(0, 'data');

        $files = Storage::disk('local')->allFiles();
        $this->assertCount(6, $files);
        foreach ($files as $file) {
            // Not under public/, the only folder served by /file/tenant
            $this->assertMatchesRegularExpression("#^imaging/study-($first|$second)/[0-9a-f]{40}\\.dcm$#", $file);
        }
    }

    public function test_files_that_do_not_belong_are_skipped_and_a_batch_can_be_sent_again(): void
    {
        $id = $this->create();
        $batch = [
            $this->dicom(1),
            $this->dicom(2),
            UploadedFile::fake()->createWithContent('notes.txt', 'not a scan'),
            UploadedFile::fake()->createWithContent('other.dcm', DicomFixture::make(['instance' => 1, 'study' => '9.9.9'])),
        ];

        $res = $this->upload($id, $batch)->assertOk()->assertJsonPath('data.accepted', 2)->assertJsonCount(2, 'data.skipped');
        $this->assertSame(['notes.txt', 'other.dcm'], array_column($res->json('data.skipped'), 'file'));

        $this->upload($id, $batch)->assertOk()->assertJsonPath('data.accepted', 2);
        $this->complete($id)->assertOk()->assertJsonPath('data.files_count', 2);
        $this->upload($id, $batch)->assertStatus(409);
    }

    public function test_a_batch_php_would_cut_short_is_refused(): void
    {
        $this->upload($this->create(), array_map(fn ($i) => $this->dicom($i), range(1, 21)))
            ->assertUnprocessable()->assertJsonValidationErrors('files');
    }

    public function test_an_empty_scan_cannot_be_completed_or_opened(): void
    {
        $id = $this->create();
        $this->complete($id)->assertUnprocessable();
        $this->postJson("/api/tenant/patients/1/imaging-studies/$id/launch", [], $this->auth())->assertStatus(409);
    }

    public function test_deleting_keeps_the_files_of_a_complete_scan_only(): void
    {
        $ready = $this->scan();
        $unfinished = $this->create();
        $this->upload($unfinished, [$this->dicom(1)]);

        foreach ([$ready, $unfinished] as $id) {
            $this->deleteJson("/api/tenant/patients/1/imaging-studies/$id", [], $this->auth())->assertOk();
        }

        $this->getJson('/api/tenant/patients/1/imaging-studies', $this->auth())->assertJsonCount(0, 'data');
        $this->assertCount(3, Storage::disk('local')->files("imaging/study-$ready"));
        $this->assertCount(0, Storage::disk('local')->files("imaging/study-$unfinished"));
        $this->assertSoftDeleted('imaging_studies', ['id' => $ready]);
    }

    // ---- permissions ------------------------------------------------------------

    public function test_each_action_needs_its_permission(): void
    {
        $id = $this->scan();
        $base = '/api/tenant/patients/1/imaging-studies';

        $this->staff(['view-images']);
        $this->getJson($base, $this->auth())->assertForbidden();
        $this->staff(['view-clinic-patients']);
        $this->getJson($base, $this->auth())->assertForbidden();

        $this->staff(['view-clinic-patients', 'view-images']);
        $this->getJson($base, $this->auth())->assertOk();
        $this->postJson("$base/$id/launch", [], $this->auth())->assertOk();
        $this->postJson($base, [], $this->auth())->assertForbidden();
        $this->deleteJson("$base/$id", [], $this->auth())->assertForbidden();
    }

    public function test_a_scan_is_only_found_through_its_own_patient(): void
    {
        $id = $this->scan();

        $this->postJson("/api/tenant/patients/2/imaging-studies/$id/launch", [], $this->auth())->assertNotFound();
        $this->deleteJson("/api/tenant/patients/2/imaging-studies/$id", [], $this->auth())->assertNotFound();
        $this->getJson('/api/tenant/patients/99/imaging-studies', $this->auth())->assertNotFound();
    }

    // ---- the planner's link and session -----------------------------------------

    public function test_the_launch_link_works_once(): void
    {
        $launch = $this->launchToken($this->scan());

        $session = $this->postJson('/api/tenant/planner/session', [], $this->bearer($launch))->assertOk()->json('data.token');
        $this->getJson('/api/tenant/planner/study', $this->bearer($session))->assertOk()->assertJsonPath('data.patient.name', 'Anon 1 clinic_a');

        $this->postJson('/api/tenant/planner/session', [], $this->bearer($launch))->assertUnauthorized()->assertJsonPath('code', 'planner_link_used');
    }

    public function test_the_launch_link_expires_after_a_minute_and_the_session_after_a_day(): void
    {
        $study = $this->scan();
        $launch = $this->launchToken($study);
        $session = $this->sessionToken($study);

        $this->travel(2)->minutes();
        $this->postJson('/api/tenant/planner/session', [], $this->bearer($launch))->assertUnauthorized()->assertJsonPath('code', 'planner_link_expired');
        $this->getJson('/api/tenant/planner/study', $this->bearer($session))->assertOk();

        $this->travel(1)->days();
        $this->getJson('/api/tenant/planner/study', $this->bearer($session))->assertUnauthorized();
    }

    public function test_planner_and_staff_tokens_are_not_interchangeable(): void
    {
        $study = $this->scan();
        $launch = $this->launchToken($study);
        $session = $this->sessionToken($study);

        // Planner tokens open nothing else in the API
        foreach ([$launch, $session] as $token) {
            $this->getJson('/api/tenant/patients', $this->bearer($token))->assertForbidden();
            $this->getJson('/api/tenant/patients/1/imaging-studies', $this->bearer($token))->assertForbidden();
            $this->postJson('/api/tenant/auth/refresh', [], $this->bearer($token))->assertForbidden();
            $this->postJson("/api/tenant/patients/1/imaging-studies/$study/launch", [], $this->bearer($token))->assertForbidden();
        }

        // The link's token reads nothing, and a session can't make another session
        $this->getJson('/api/tenant/planner/study', $this->bearer($launch))->assertUnauthorized();
        $this->postJson('/api/tenant/planner/session', [], $this->bearer($session))->assertUnauthorized();

        // A normal login doesn't open the planner routes
        $this->getJson('/api/tenant/planner/study', $this->auth())->assertUnauthorized();
        $this->getJson('/api/tenant/planner/study')->assertUnauthorized();

        // A token made right after a planner token is a normal one
        EnsurePlannerToken::issue(User::find(1), ImagingStudy::find($study), EnsurePlannerToken::SESSION);
        $this->assertNull(JWTAuth::setToken(JWTAuth::fromUser(User::find(1)))->getPayload()->get('planner'));
    }

    public function test_an_open_session_follows_the_users_permissions_and_the_scan(): void
    {
        $study = $this->scan();
        $session = $this->bearer($this->sessionToken($study));
        $plan = ['plan' => $this->plan(), 'revision' => 0];

        $this->staff(['view-clinic-patients', 'view-images']);
        $this->getJson('/api/tenant/planner/study', $session)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->putJson('/api/tenant/planner/study/plan', $plan, $session)->assertForbidden();

        $this->staff(['view-clinic-patients']);
        $this->getJson('/api/tenant/planner/study/files', $session)->assertForbidden();

        $this->staff(self::ALL);
        DB::table('users')->where('id', 1)->update(['is_active' => false]);
        $this->getJson('/api/tenant/planner/study', $session)->assertUnauthorized();

        DB::table('users')->where('id', 1)->update(['is_active' => true]);
        $this->deleteJson("/api/tenant/patients/1/imaging-studies/$study", [], $this->auth())->assertOk();
        $this->getJson('/api/tenant/planner/study', $session)->assertNotFound();
    }

    // ---- tenant isolation -------------------------------------------------------

    public function test_another_clinic_sees_nothing_even_with_the_same_ids(): void
    {
        $study = $this->scan();
        $staff = $this->auth();
        $launch = $this->bearer($this->launchToken($study));
        $session = $this->bearer($this->sessionToken($study));

        // Clinic B has a patient 1, a user 1 and a scan with the same id
        $this->useClinic('clinic_b');
        $this->assertSame($study, $this->scan('7.7.7'));

        // Clinic A's tokens pointed at clinic B (as X-Tenant-ID would do)
        $this->getJson('/api/tenant/patients/1/imaging-studies', $staff)->assertForbidden();
        $this->postJson('/api/tenant/planner/session', [], $launch)->assertUnauthorized();
        $this->getJson('/api/tenant/planner/study', $session)->assertUnauthorized();
        $this->getJson('/api/tenant/planner/study/files', $session)->assertUnauthorized();
        $this->putJson('/api/tenant/planner/study/plan', ['plan' => $this->plan(), 'revision' => 0], $session)->assertUnauthorized();

        // Clinic B's own staff see clinic B's scan only
        $this->getJson('/api/tenant/patients/1/imaging-studies', $this->auth())->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame('7.7.7', ImagingStudy::find($study)->study_instance_uid);
    }

    // ---- reading the scan and saving the plan -----------------------------------

    public function test_the_planner_downloads_the_exact_files(): void
    {
        $session = $this->bearer($this->sessionToken($this->scan()));

        $res = $this->get('/api/tenant/planner/study/files', $session)->assertOk();
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $files = $this->multipart($res);

        $this->assertCount(3, $files);
        $sent = array_map(fn ($i) => DicomFixture::make(['instance' => $i]), [1, 2, 3]);
        $this->assertEqualsCanonicalizing(array_map('sha1', $sent), array_map('sha1', $files));

        // The rest, after a part that stopped at file 2
        $this->assertCount(1, $this->multipart($this->get('/api/tenant/planner/study/files?offset=2', $session)));
        $this->getJson('/api/tenant/planner/study/files?offset=3', $session)->assertNotFound();
    }

    public function test_a_plan_is_saved_as_sent_and_never_overwritten_by_an_older_one(): void
    {
        $study = $this->scan();
        $session = $this->bearer($this->sessionToken($study));
        $this->getJson('/api/tenant/planner/study', $session)->assertJsonPath('data.plan', null)->assertJsonPath('data.plan_revision', 0);

        $plan = $this->plan();
        $this->putJson('/api/tenant/planner/study/plan', ['plan' => $plan, 'revision' => 0], $session)
            ->assertOk()->assertJsonPath('data.plan_revision', 1);

        $saved = json_decode($this->getJson('/api/tenant/planner/study', $session)->getContent())->data->plan;
        $this->assertEquals(json_decode(json_encode($plan)), $saved);
        $this->assertSame('', $saved->report->clinic);       // not null
        $this->assertSame(' 36 ', $saved->implants[0]->name); // not trimmed
        $this->assertSame('{}', json_encode($saved->extra));  // not []

        // A second window still on revision 0
        $this->putJson('/api/tenant/planner/study/plan', ['plan' => ['implants' => []] + $plan, 'revision' => 0], $session)
            ->assertStatus(409)->assertJsonPath('code', 'revision_conflict');
        $this->assertCount(1, ImagingStudy::find($study)->plan->implants);

        $this->getJson('/api/tenant/patients/1/imaging-studies', $this->auth())->assertJsonPath('data.0.has_plan', true);
    }

    public function test_a_plan_made_on_another_scan_is_refused(): void
    {
        $study = $this->scan();
        $session = $this->bearer($this->sessionToken($study));

        foreach (['9.9.9', null] as $uid) {
            $this->putJson('/api/tenant/planner/study/plan', ['plan' => ['studyInstanceUID' => $uid] + $this->plan(), 'revision' => 0], $session)
                ->assertUnprocessable()->assertJsonPath('code', 'plan_scan_mismatch');
        }
        $this->assertSame(0, ImagingStudy::find($study)->plan_revision);
    }

    // ---- merging patients -------------------------------------------------------

    public function test_merging_patients_moves_their_scans(): void
    {
        $id = $this->scan();
        foreach (['cases', 'bills', 'reservations', 'recipes', 'booking_requests', 'automation_targets', 'conversations'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('patient_id')->nullable();
                $t->string('channel')->nullable();
                $t->softDeletes();
            });
        }
        foreach (['notes' => 'noteable', 'images' => 'imageable'] as $table => $morph) {
            Schema::create($table, function (Blueprint $t) use ($morph) {
                $t->id();
                $t->string('type')->nullable();
                $t->morphs($morph);
                $t->softDeletes();
                $t->timestamps();
            });
        }

        app(PatientMergeService::class)->merge(Patient::find(2), Patient::find(1));

        $this->getJson('/api/tenant/patients/2/imaging-studies', $this->auth())->assertOk()->assertJsonPath('data.0.id', $id);
    }

    // ---- helpers ----------------------------------------------------------------

    /**
     * Each request starts with fresh auth services, as under PHP-FPM: jwt-auth's
     * singletons otherwise carry one request's claims and guard into the next.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        foreach (array_keys($this->app->getBindings()) as $abstract) {
            if ($abstract === 'auth.driver' || str_starts_with($abstract, 'tymon.jwt')) {
                $this->app->forgetInstance($abstract);
            }
        }
        $this->app['auth']->forgetGuards();
        Facade::clearResolvedInstance('tymon.jwt.auth');

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function create(?string $name = null): int
    {
        return $this->postJson('/api/tenant/patients/1/imaging-studies', ['name' => $name], $this->auth())->assertCreated()->json('data.id');
    }

    private function upload(int $study, array $files): TestResponse
    {
        return $this->post("/api/tenant/patients/1/imaging-studies/$study/files", ['files' => $files], $this->auth() + ['Accept' => 'application/json']);
    }

    private function complete(int $study): TestResponse
    {
        return $this->postJson("/api/tenant/patients/1/imaging-studies/$study/complete", [], $this->auth());
    }

    private function dicom(int $instance, string $study = '1.2.3.4.100'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent("$instance.dcm", DicomFixture::make(['instance' => $instance, 'study' => $study]));
    }

    /** A complete three-slice scan of patient 1. */
    private function scan(string $uid = '1.2.3.4.100', ?string $name = null): int
    {
        $id = $this->create($name);
        $this->upload($id, array_map(fn ($i) => $this->dicom($i, $uid), [1, 2, 3]))->assertOk()->assertJsonPath('data.accepted', 3);
        $this->complete($id)->assertOk();

        return $id;
    }

    private function launchToken(int $study): string
    {
        $url = $this->postJson("/api/tenant/patients/1/imaging-studies/$study/launch", [], $this->auth())->assertOk()->json('data.url');
        $this->assertStringStartsWith('https://planner.test/#token=', $url);

        return substr($url, strlen('https://planner.test/#token='));
    }

    private function sessionToken(int $study): string
    {
        return $this->postJson('/api/tenant/planner/session', [], $this->bearer($this->launchToken($study)))->assertOk()->json('data.token');
    }

    /** What DenCT's getPlan() returns, shortened. */
    private function plan(): array
    {
        return [
            'version' => 1,
            'studyInstanceUID' => '1.2.3.4.100',
            'implants' => [['id' => 'i1', 'name' => ' 36 ', 'position' => [1.5, -2.25, 3.125], 'diameter' => 4.1, 'length' => 10]],
            'anatomy' => [],
            'report' => ['clinic' => ''],
            'extra' => new \stdClass(),
        ];
    }

    /** @return string[] the files in a multipart/form-data response */
    private function multipart(TestResponse $res): array
    {
        $boundary = explode('boundary=', $res->assertOk()->headers->get('Content-Type'))[1];
        $parts = array_slice(explode("--$boundary", $res->streamedContent()), 1, -1);

        return array_map(fn ($part) => substr(explode("\r\n\r\n", $part, 2)[1], 0, -2), $parts);
    }

    private function bearer(string $token): array
    {
        return ['Authorization' => "Bearer $token"];
    }

    /** User 1 of the current clinic, signed in as the login does. */
    private function auth(): array
    {
        JWTAuth::factory()->emptyClaims();

        return $this->bearer(JWTAuth::claims(['tenant_id' => tenant('id')])->fromUser(User::find(1)));
    }

    private function staff(array $permissions): void
    {
        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }
        User::find(1)->syncPermissions($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function useClinic(string $clinic): void
    {
        config(['database.default' => $clinic]);
        DB::setDefaultConnection($clinic);
        tenancy()->tenant = (new Tenant())->forceFill(['id' => $clinic]);
        tenancy()->initialized = true;
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('local'); // a tenant's disk is its own folder
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->boolean('is_active')->default(true);
            $t->softDeletes();
            $t->timestamps();
        });
        DB::table('users')->insert(['id' => 1, 'name' => 'Dr. Test']);
        Schema::create('patients', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            foreach (['phone', 'phone2', 'address', 'systemic_conditions', 'notes', 'note', 'identifier', 'rx_id', 'tooth_details', 'birth_date', 'credit_balance_add_at'] as $column) {
                $t->string($column)->nullable();
            }
            foreach (['age', 'sex', 'doctor_id', 'from_where_come_id', 'credit_balance', 'updator_id'] as $column) {
                $t->integer($column)->nullable();
            }
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('clinic_settings', function (Blueprint $t) {
            $t->id();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->string('setting_type')->default('string');
            $t->text('description')->nullable();
            $t->boolean('is_active')->default(true);
            $t->softDeletes();
            $t->timestamps();
        });
        (require base_path('database/migrations/tenant/2025_12_07_200612_create_permission_tables.php'))->up();
        (require base_path(self::SETTING))->up();
        (require base_path(self::TABLE))->up();
    }
}
