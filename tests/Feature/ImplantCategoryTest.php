<?php

namespace Tests\Feature;

use App\Http\Middleware\InitializeTenancyByHeader;
use App\Http\Middleware\JwtMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class ImplantCategoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately isolated memory database: never migrate or reset a clinic.
        config([
            'database.default' => 'implant_category_test',
            'database.connections.implant_category_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
        ]);
        DB::purge('implant_category_test');

        // The table as it was before the is_implant migration.
        Schema::create('case_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('name_en')->nullable();
            $table->string('category_type')->nullable();
            $table->boolean('is_orthodontic')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->integer('order')->nullable();
            $table->integer('item_cost')->default(0);
            $table->boolean('without_detect_tooth')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        $this->withoutMiddleware([JwtMiddleware::class, InitializeTenancyByHeader::class]);
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id' => 1, 'name' => 'Admin']);
        $user->shouldReceive('hasPermissionTo')->andReturn(true);
        $user->shouldReceive('hasRole')->andReturn(true);
        $this->actingAs($user);
    }

    private function migrate(): void
    {
        $migration = require database_path('migrations/tenant/2026_12_07_000001_add_is_implant_to_case_categories_table.php');
        $migration->up();
    }

    public function test_existing_dental_categories_named_like_implants_are_flagged(): void
    {
        DB::table('case_categories')->insert([
            ['id' => 1, 'name' => 'زراعة', 'name_ar' => null, 'name_en' => null, 'category_type' => 'dental'],
            ['id' => 2, 'name' => 'Surgery', 'name_ar' => null, 'name_en' => 'Dental Implant', 'category_type' => 'dental'],
            ['id' => 3, 'name' => 'زراعة شعر', 'name_ar' => null, 'name_en' => null, 'category_type' => 'beauty'],
            ['id' => 4, 'name' => 'Fixture', 'name_ar' => null, 'name_en' => null, 'category_type' => 'dental'],
            ['id' => 5, 'name' => 'حشوة', 'name_ar' => null, 'name_en' => null, 'category_type' => 'dental'],
            ['id' => 6, 'name' => 'IMPLANT crown', 'name_ar' => null, 'name_en' => null, 'category_type' => null],
        ]);

        $this->migrate();

        $flagged = DB::table('case_categories')->where('is_implant', true)->orderBy('id')->pluck('id')->all();
        $this->assertSame([1, 2, 6], $flagged);
    }

    public function test_any_category_can_be_flagged_as_implant_whatever_its_name(): void
    {
        $this->migrate();

        $created = $this->postJson('/api/case-categories', [
            'name' => 'Fixture', 'category_type' => 'dental', 'is_implant' => true,
        ])->assertCreated()->assertJsonPath('data.is_implant', true);

        $id = $created->json('data.id');
        $this->assertTrue((bool) DB::table('case_categories')->where('id', $id)->value('is_implant'));

        $this->putJson("/api/case-categories/{$id}", ['name' => 'Fixture', 'category_type' => 'dental', 'is_implant' => false])
            ->assertOk()->assertJsonPath('data.is_implant', false);

        $this->postJson('/api/case-categories', ['name' => 'Crown', 'category_type' => 'dental', 'is_implant' => 'yes'])
            ->assertUnprocessable()->assertJsonValidationErrors(['is_implant']);
    }

    public function test_a_category_created_without_the_flag_takes_it_from_its_name(): void
    {
        $this->migrate();

        // The add-case dialog creates categories with only a name.
        $this->postJson('/api/case-categories', ['name' => 'زراعة فورية', 'category_type' => 'dental'])
            ->assertCreated()->assertJsonPath('data.is_implant', true);
        $this->postJson('/api/case-categories', ['name' => 'Bridge', 'category_type' => 'dental'])
            ->assertCreated()->assertJsonPath('data.is_implant', false);
        $this->postJson('/api/case-categories', ['name' => 'زراعة شعر', 'category_type' => 'beauty'])
            ->assertCreated()->assertJsonPath('data.is_implant', false);

        // A value the clinic chose is kept, even against the name.
        $this->postJson('/api/case-categories', ['name' => 'زراعة عظم', 'category_type' => 'dental', 'is_implant' => false])
            ->assertCreated()->assertJsonPath('data.is_implant', false);
    }
}
