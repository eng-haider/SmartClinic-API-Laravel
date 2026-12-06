<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\CaseModel;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * App\Traits\RecordsActivity: who changed what, in the clinic's activity_log.
 */
class ActivityLogTest extends TestCase
{
    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never migrate or reset a clinic.
        config([
            'database.default' => 'activity_log_test',
            'database.connections.activity_log_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
        ]);
        DB::purge('activity_log_test');
        $this->createSchema();

        $this->secretary = User::create(['name' => 'Secretary', 'phone' => '0770', 'password' => 'secret-1']);
        $this->actingAs($this->secretary);
    }

    public function test_a_payment_change_is_logged_with_who_and_what_changed(): void
    {
        $bill = $this->pay(100);

        $created = $this->lastActivity();
        $this->assertSame('bills', $created->log_name);
        $this->assertSame('created', $created->event);
        $this->assertTrue($created->subject->is($bill));
        $this->assertTrue($created->causer->is($this->secretary));
        $this->assertSame(100, $created->properties['attributes']['price']);
        $this->assertArrayNotHasKey('updated_at', $created->properties['attributes']);

        $bill->update(['price' => 150]);

        $updated = $this->lastActivity();
        $this->assertSame('updated', $updated->event);
        // Only what changed, not timestamps or the editor's id
        $this->assertSame(['price' => 150], $updated->properties['attributes']);
        $this->assertSame(['price' => 100], $updated->properties['old']);
    }

    public function test_a_deleted_payment_keeps_what_it_was_and_a_restore_is_logged(): void
    {
        $bill = $this->pay(250);

        $bill->delete();
        $deleted = $this->lastActivity();
        $this->assertSame('deleted', $deleted->event);
        $this->assertSame(250, $deleted->properties['old']['price']);
        $this->assertTrue($deleted->causer->is($this->secretary));

        $bill->restore();
        $this->assertSame('restored', $this->lastActivity()->event);
    }

    public function test_secrets_are_logged_as_changed_without_their_values(): void
    {
        $this->secretary->update(['password' => 'secret-2']);

        $changed = $this->lastActivity();
        $this->assertSame('users', $changed->log_name);
        $this->assertSame(['password' => '********'], $changed->properties['attributes']);
        $this->assertSame(['password' => '********'], $changed->properties['old']);

        // A device token that changes by itself is not activity
        $before = Activity::count();
        $this->secretary->update(['onesignal_player_id' => 'device-1']);
        $this->assertSame($before, Activity::count());

        $patient = Patient::create(['name' => 'Patient']);
        $this->assertNotEmpty($patient->public_token);
        $this->assertSame('********', $this->lastActivity()->properties['attributes']['public_token']);
        $this->assertSame('Patient', $this->lastActivity()->properties['attributes']['name']);
    }

    public function test_quiet_writes_and_disabled_logging_are_not_logged(): void
    {
        $bill = $this->pay(100);
        $before = Activity::count();

        Bill::withoutEvents(fn () => Bill::create(['billable_id' => 1, 'billable_type' => CaseModel::class, 'price' => 5]));
        $bill->price = 120;
        $bill->saveQuietly();
        DB::table('bills')->where('id', $bill->id)->update(['price' => 130]);
        activity()->withoutLogs(fn () => $bill->fresh()->update(['price' => 140]));

        $this->assertSame($before, Activity::count());
    }

    public function test_saving_still_works_in_a_clinic_whose_log_table_is_not_migrated_yet(): void
    {
        $this->pay(100);

        // Another clinic's database, migrated before the activity log existed
        config(['database.connections.clinic_not_migrated' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'clinic_not_migrated']);
        DB::purge('clinic_not_migrated');
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('billable_id');
            $table->string('billable_type');
            $table->bigInteger('price');
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('price')->nullable();
            $table->boolean('is_paid')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        $bill = Bill::create(['billable_id' => 1, 'billable_type' => CaseModel::class, 'price' => 100]);
        $bill->update(['price' => 175]);

        $this->assertSame(175, $bill->fresh()->price);
        $this->assertFalse(Schema::hasTable('activity_log'));
    }

    private function pay(int $price): Bill
    {
        return Bill::create(['patient_id' => 1, 'billable_id' => 1, 'billable_type' => CaseModel::class, 'price' => $price]);
    }

    private function lastActivity(): Activity
    {
        return Activity::query()->latest('id')->firstOrFail();
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('onesignal_player_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->softDeletes();
            $table->timestamps();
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
        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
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
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
            $table->boolean('use_credit')->default(false);
            $table->timestamp('bill_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // The clinic migration itself, so the test covers the real table
        (require database_path('migrations/tenant/2026_12_06_000001_create_activity_log_table.php'))->up();

        DB::table('patients')->insert(['id' => 1, 'name' => 'Existing patient']);
        DB::table('cases')->insert(['id' => 1, 'patient_id' => 1, 'price' => 500]);
    }
}
