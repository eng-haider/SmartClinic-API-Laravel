<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\AuthService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every Arabic clinic name used to become the same ID ("__", "___1", "___2"…), and one
 * left in `clinics` by a deleted clinic stopped all of them from registering. The
 * register page then showed the raw SQL error.
 */
class ClinicRegistrationTest extends TestCase
{
    private const FORM = [
        'name' => 'Test Doctor', 'phone' => '07000000001', 'clinic_name' => 'عيادة النور', 'specialty' => 'dental',
        'password' => 'password123', 'password_confirmation' => 'password123',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Only what registration reads: the full migrations need MySQL and a remote database
        foreach (['tenants', 'clinics'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('name');
                $table->softDeletes();
            });
        }
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone');
            $table->string('password');
            $table->string('clinic_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('database_pool', function (Blueprint $table) {
            $table->id();
            $table->string('status');
        });
    }

    public function test_names_in_any_language_become_a_usable_id(): void
    {
        $this->assertSame('_aayad_alnor', Tenant::uniqueIdFor('عيادة النور'));
        $this->assertSame('_smile_clinic', Tenant::uniqueIdFor('Smile Clinic'));
        $this->assertSame('_clinic', Tenant::uniqueIdFor('🦷'));
        $this->assertNotSame(Tenant::uniqueIdFor('عيادة النور'), Tenant::uniqueIdFor('عيادة الأمل'));

        foreach (['کلینیکی ددانی ڕێژین', str_repeat('خ', 255)] as $name) {
            $this->assertMatchesRegularExpression('/^_[a-z0-9_]{2,50}$/', Tenant::uniqueIdFor($name));
        }
    }

    public function test_an_id_left_by_a_deleted_clinic_is_not_reused(): void
    {
        DB::table('clinics')->insert(['id' => '_aayad_alnor', 'name' => 'x', 'deleted_at' => now()]);
        $this->assertSame('_aayad_alnor_1', Tenant::uniqueIdFor('عيادة النور'));

        DB::table('users')->insert(['name' => 'x', 'phone' => '07000000002', 'password' => 'x', 'clinic_id' => '_aayad_alnor_1']);
        $this->assertSame('_aayad_alnor_2', Tenant::uniqueIdFor('عيادة النور'));
    }

    public function test_the_register_page_never_shows_a_database_error(): void
    {
        $this->mock(AuthService::class)->shouldReceive('register')
            ->andThrow(new \RuntimeException("SQLSTATE[23000]: Duplicate entry '___7' (SQL: insert into `clinics`)"));

        $this->postJson('/api/auth/register', self::FORM, ['Accept-Language' => 'ar'])
            ->assertStatus(500)
            ->assertJson(['success' => false, 'message' => 'تعذر إنشاء الحساب، يرجى المحاولة مرة أخرى أو التواصل مع الدعم.'])
            ->assertDontSee('SQLSTATE');
    }

    public function test_no_free_database_gives_a_clear_message(): void
    {
        $this->postJson('/api/auth/register', self::FORM, ['Accept-Language' => 'en'])
            ->assertStatus(422)
            ->assertJson(['message' => 'Registration is not available right now. Please contact support.']);
    }
}
