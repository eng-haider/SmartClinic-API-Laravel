<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Patient;
use App\Models\CaseModel;
use App\Models\CaseCategory;
use App\Models\Status;
use App\Models\Note;
use App\Models\Bill;
use App\Models\Image;
use App\Models\ClinicExpense;
use App\Models\ClinicExpenseCategory;
use Spatie\Permission\Models\Role;
use Database\Seeders\Concerns\ConvertsOldToothParts;
use Database\Seeders\Concerns\MapsOldPatientSex;

class OldDatabaseMigrationSeeder extends Seeder
{
    use ConvertsOldToothParts;
    use MapsOldPatientSex;

    /**
     * ============================================================
     * CONFIGURATION - Set the clinic ID you want to migrate
     * ============================================================
     *
     * Set the old clinic ID to migrate data for.
     * Each clinic becomes a tenant in the new system.
     */
    private int $oldClinicId = 139; // <-- CHANGE THIS to the clinic ID you want to migrate

    /**
     * The tenant ID to use (will be generated from clinic name)
     */
    private string $tenantId = '';

    /**
     * Old DB connection name (defined in config/database.php)
     */
    private string $oldDb = 'mysql_old';

    /**
     * ID mappings: old_id => new_id
     */
    private array $userIdMap = [];
    private array $doctorIdMap = [];
    private array $patientIdMap = [];
    private array $caseCategoryIdMap = [];
    private array $statusIdMap = [];
    private array $caseIdMap = [];
    private array $expenseCategoryIdMap = [];

    /**
     * Old reservation status => new status. Old reservations only use 1 (فعال: still
     * waiting) and 2 (متوقف: the old waiting list shows it as "تمت الزيارة", visited).
     * New: 1 = Pending, 3 = Completed. Anything else becomes Pending.
     */
    private const RESERVATION_STATUS_MAP = [1 => 1, 2 => 3];

    private int $reservationCount = 0;

    /**
     * Folder (on the tenant's public disk) that the old image files are copied into.
     */
    private const OLD_IMAGE_FOLDER = 'images/document/';

    /**
     * old case id => ['patient_id' => int, 'doctor_id' => ?int, 'created_at' => ?string] (used by bills/images)
     */
    private array $caseOwnerMap = [];

    /**
     * old patient id => old created_at (used by images)
     */
    private array $patientCreatedAt = [];

    /**
     * Cached table list of the old DB, and the fallback user for orphan records.
     */
    private array $oldTables = [];
    private ?int $fallbackUserId = null;

    /**
     * The old-DB query selecting this clinic's patients (reused by verifyMigration()).
     */
    private ?\Illuminate\Database\Query\Builder $oldPatientQuery = null;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->command->info('');
        $this->command->info('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
        $this->command->info('🔄 OLD DATABASE MIGRATION SEEDER');
        $this->command->info('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
        $this->command->info("   Migrating clinic ID: {$this->oldClinicId}");
        
        // Test old database connection
        try {
            $dbName = DB::connection($this->oldDb)->getDatabaseName();
            $this->command->info("   Old database: {$dbName}");
        } catch (\Exception $e) {
            $this->command->error("❌ Cannot connect to old database: " . $e->getMessage());
            return;
        }
        
        $this->command->info('');

        // 1. Get old clinic info
        $oldClinic = DB::connection($this->oldDb)->table('clinics')->where('id', $this->oldClinicId)->first();

        if (!$oldClinic) {
            $this->command->warn("⚠ Clinic with ID {$this->oldClinicId} not found in old database!");
            $this->command->info("   Creating default clinic information...");
            
            // Create a default clinic object
            $oldClinic = (object) [
                'id' => $this->oldClinicId,
                'name' => 'Clinic ' . $this->oldClinicId,
                'address' => null,
                'rx_img' => null,
                'whatsapp_template_sid' => null,
                'whatsapp_message_count' => 20,
                'whatsapp_phone' => null,
                'show_image_case' => 0,
            ];
        }

        $this->command->info("📋 Using clinic: {$oldClinic->name}");

        // 2. Generate tenant ID
        $this->tenantId = 'clinic_' . $this->oldClinicId;

        // 3. Check if tenant already exists
        $existingTenant = Tenant::find($this->tenantId);
        if ($existingTenant) {
            $this->command->warn("⚠ Tenant '{$this->tenantId}' already exists. Deleting and recreating...");
            $existingTenant->delete();
        }

        // 4. Create the tenant
        $this->command->info("🏥 Creating tenant: {$this->tenantId}");
        
        // Database name must match what tenancy connects to: prefix + tenant id + suffix
        $dbName = config('tenancy.database.prefix', 'tenant') . $this->tenantId . config('tenancy.database.suffix', '');

        $this->command->info("   Database: {$dbName}");
        $this->command->info("   Using credentials from .env (DB_USERNAME and DB_PASSWORD)");
        
        $tenant = Tenant::create([
            'id' => $this->tenantId,
            'name' => $oldClinic->name,
            'address' => $oldClinic->address,
            'rx_img' => $oldClinic->rx_img,
            'whatsapp_template_sid' => $oldClinic->whatsapp_template_sid ?? null,
            'whatsapp_message_count' => $oldClinic->whatsapp_message_count ?? 20,
            'whatsapp_phone' => $oldClinic->whatsapp_phone ?? null,
            'show_image_case' => $oldClinic->show_image_case ?? 0,
            // Database credentials - use same as central DB
            'db_name' => $dbName,
            'db_username' => config('database.connections.mysql.username'),
            'db_password' => config('database.connections.mysql.password'),
        ]);

        // Create the tenant database (TenantCreated jobs are disabled in TenancyServiceProvider).
        // On Hostinger shared hosting this fails — create the database in hPanel first.
        try {
            DB::statement("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (\Throwable $e) {
            $this->command->warn("⚠ Could not create database {$dbName}: " . $e->getMessage());
            $this->command->warn("  Create it manually (hPanel → Databases) and run the seeder again.");
        }

        // 5. Run tenant-scoped migration
        $this->command->info("📦 Running tenant migrations...");

        $verified = $tenant->run(function () {
            // Run all tenant migrations first
            \Illuminate\Support\Facades\Artisan::call('migrate', [
                '--path' => 'database/migrations/tenant',
                '--force' => true,
            ]);
            
            // Clear ALL existing data first to avoid duplicates
            $this->command->info("🧹 Clearing existing data...");
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            DB::table('clinic_expenses')->truncate();
            DB::table('clinic_expense_categories')->truncate();
            DB::table('images')->truncate();
            DB::table('reservations')->truncate();
            DB::table('bills')->truncate();
            DB::table('notes')->truncate();
            DB::table('cases')->truncate();
            DB::table('patients')->truncate();
            DB::table('users')->truncate();
            DB::table('statuses')->truncate();
            DB::table('case_categories')->truncate();
            DB::table('model_has_roles')->truncate();
            DB::table('model_has_permissions')->truncate();
            DB::table('role_has_permissions')->truncate();
            DB::table('roles')->truncate();
            DB::table('permissions')->truncate();
            // A re-run gives every record a new id, so earlier log entries would point at the wrong ones
            if (Schema::hasTable('activity_log')) {
                DB::table('activity_log')->truncate();
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            $this->command->info("   ✓ All tables cleared");

            // Copied history is not activity: don't fill the new activity log with
            // thousands of "created" entries without a user
            activity()->disableLogging();

            // Run tenant seeders for roles/permissions first
            $this->call(TenantDatabaseSeeder::class);

            // Now migrate the data
            $this->mapStatuses();
            $this->migrateCaseCategories();
            $this->migrateUsers();
            $this->migratePatients();
            $this->migrateReservations();
            $this->migrateCases();
            $this->migrateSessions();
            $this->migrateBills();
            $this->migrateImages();
            $this->migrateExpenseCategories();
            $this->migrateExpenses();

            $ok = $this->verifyMigration();
            activity()->enableLogging();

            return $ok;
        });

        $this->command->info('');
        $this->command->info('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
        if ($verified) {
            $this->command->info('✅ MIGRATION COMPLETED SUCCESSFULLY! (all checks match the old DB)');
        } else {
            $this->command->error('❌ MIGRATION FINISHED WITH MISMATCHES - see the ✗ rows in the verification table above');
        }
        $this->command->info('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
        $this->command->info("   Tenant ID: {$this->tenantId}");
        $this->command->info("   Clinic: {$oldClinic->name}");
        $this->command->info("   Users migrated: " . count($this->userIdMap));
        $this->command->info("   Patients migrated: " . count($this->patientIdMap));
        $this->command->info("   Reservations migrated: {$this->reservationCount}");
        $this->command->info("   Cases migrated: " . count($this->caseIdMap));
        $this->command->info("   Statuses migrated: " . count($this->statusIdMap));
        $this->command->info("   Case Categories migrated: " . count($this->caseCategoryIdMap));
        $this->command->info("   Expense Categories migrated: " . count($this->expenseCategoryIdMap));
        $this->command->info('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
    }

    /**
     * Map old status IDs to new status IDs.
     * 
     * The TenantDatabaseSeeder already creates 4 default statuses:
     *   1 = قيد الانتظار (Pending)
     *   2 = قيد التنفيذ (In Progress)
     *   3 = مكتمل (Completed)
     *   4 = ملغي (Cancelled)
     * 
     * Old case statuses:
     *   42 = لم تنتهي (binding) → maps to 2 (In Progress)
     *   43 = مكتمله (completed) → maps to 3 (Completed)
     */
    private function mapStatuses(): void
    {
        $this->command->info('📌 Mapping statuses...');

        // Only map the statuses used by cases (42 and 43)
        $this->statusIdMap[42] = 2; // لم تنتهي → قيد التنفيذ (In Progress)
        $this->statusIdMap[43] = 3; // مكتمله → مكتمل (Completed)

        $this->command->info("   ✓ Old status 42 (لم تنتهي) → New status 2 (In Progress)");
        $this->command->info("   ✓ Old status 43 (مكتمله) → New status 3 (Completed)");
    }

    /**
     * Migrate this clinic's case categories from old DB.
     * Old: case_categories (id, name_ar, name_en, order, clinic_id, item_cost, is_without_tooth)
     * New: case_categories (id, name, order, item_cost, without_detect_tooth)
     *
     * Old categories are per clinic (case_categories.clinic_id), so only this clinic's are
     * copied. A case that uses another clinic's category pulls it in through mapCaseCategory().
     */
    private function migrateCaseCategories(): void
    {
        $this->command->info('📁 Migrating case categories...');

        $oldCategories = DB::connection($this->oldDb)
            ->table('case_categories')
            ->where('clinic_id', (string) $this->oldClinicId)
            ->orderBy('id')
            ->get();

        foreach ($oldCategories as $oldCategory) {
            $this->createCaseCategory($oldCategory);
        }

        $this->command->info("   ✓ Migrated {$oldCategories->count()} case categories");
    }

    /**
     * New category id for an old one, copying the old category on first use.
     */
    private function mapCaseCategory($oldCategoryId): ?int
    {
        if (!$oldCategoryId) {
            return null;
        }

        if (!isset($this->caseCategoryIdMap[$oldCategoryId])) {
            $oldCategory = DB::connection($this->oldDb)->table('case_categories')->where('id', $oldCategoryId)->first();
            if (!$oldCategory) {
                return null;
            }
            $this->createCaseCategory($oldCategory);
        }

        return $this->caseCategoryIdMap[$oldCategoryId];
    }

    private function createCaseCategory(object $oldCategory): void
    {
        $newCategory = CaseCategory::create([
            'name' => $oldCategory->name_ar ?? $oldCategory->name_en,
            'order' => $oldCategory->order ?? 0,
            'item_cost' => $oldCategory->item_cost ?? 0,
            'without_detect_tooth' => (bool) ($oldCategory->is_without_tooth ?? false),
        ]);

        // Preserve original timestamps
        $newCategory->created_at = $oldCategory->created_at;
        $newCategory->updated_at = $oldCategory->updated_at;
        $newCategory->saveQuietly();

        $this->caseCategoryIdMap[$oldCategory->id] = $newCategory->id;
        $this->command->info("   ✓ Case Category: {$newCategory->name} (old:{$oldCategory->id} → new:{$newCategory->id})");
    }

    /**
     * Migrate users from old DB.
     * Old role_id mapping:
     *   - NULL  → Patient (DO NOT create as user, only as patient)
     *   - 5     → clinic_super_doctor
     *   - 4     → doctor
     *   - 3, 6  → secretary
     * 
     * Only migrate users who belong to this clinic's doctors or are linked to this clinic.
     */
    private function migrateUsers(): void
    {
        $this->command->info('👥 Migrating users...');

        // Some dumps (e.g. smart_clinic_old) ship without the `users` table.
        // Rebuild staff from doctors/secretaries instead.
        if (!$this->oldTableExists('users')) {
            $this->command->warn('   ⚠ Old DB has no `users` table, rebuilding staff from doctors/secretaries');
            $this->migrateUsersFromStaffTables();
            return;
        }

        // Get all doctor IDs for this clinic from the old doctors table
        $oldDoctorRecords = DB::connection($this->oldDb)
            ->table('doctors')
            ->where('clinics_id', $this->oldClinicId)
            ->get();

        // Collect user IDs of doctors in this clinic
        $clinicUserIds = $oldDoctorRecords->pluck('user_id')->toArray();

        // Also get users directly linked to this clinic via clinic_id.
        // The old app stored patient accounts with role_id 3 (secretary), so role 3 users
        // only count as staff when they are in the `secretaries` table.
        $clinicDirectUsers = DB::connection($this->oldDb)
            ->table('users')
            ->where('clinic_id', $this->oldClinicId)
            ->whereNotNull('role_id')
            ->where('role_id', '!=', 3)
            ->pluck('id')
            ->toArray();

        $clinicSecretaryUsers = $this->oldTableExists('secretaries')
            ? DB::connection($this->oldDb)
                ->table('secretaries')
                ->where('clinics_id', $this->oldClinicId)
                ->pluck('user_id')
                ->toArray()
            : [];

        $allUserIds = array_unique(array_merge($clinicUserIds, $clinicDirectUsers, $clinicSecretaryUsers));

        if (empty($allUserIds)) {
            $this->command->warn('   ⚠ No users found for this clinic');
            return;
        }

        // Get old users with role_id (not null = not patients)
        $oldUsers = DB::connection($this->oldDb)
            ->table('users')
            ->whereIn('id', $allUserIds)
            ->whereNotNull('role_id')
            ->get();

        foreach ($oldUsers as $oldUser) {
            // Map old role_id to new Spatie role
            $newRole = $this->mapOldRoleToNew($oldUser->role_id);

            if (!$newRole) {
                $this->command->warn("   ⚠ Skipping user {$oldUser->name} (unknown role_id: {$oldUser->role_id})");
                continue;
            }

            // Check for duplicate phone
            $phone = $oldUser->phone ?? ('old_' . $oldUser->id);
            $existingUser = User::where('phone', $phone)->first();

            if ($existingUser) {
                $this->userIdMap[$oldUser->id] = $existingUser->id;
                $this->command->warn("   ⚠ User with phone {$phone} already exists, mapping old:{$oldUser->id} → existing:{$existingUser->id}");
                continue;
            }

            // Use the old password hash directly (bypass Laravel's hash validation)
            // Insert directly into database to avoid model password hashing
            $userId = DB::table('users')->insertGetId([
                'name' => $oldUser->name,
                'email' => $oldUser->email,
                'phone' => $phone,
                'password' => $oldUser->password ?? Hash::make('12345678'),
                'is_active' => true,
                'created_at' => $oldUser->created_at,
                'updated_at' => $oldUser->updated_at,
            ]);

            // Get the created user instance for role assignment
            $newUser = User::find($userId);

            // Assign Spatie role
            $newUser->assignRole($newRole);

            $this->userIdMap[$oldUser->id] = $newUser->id;
            $this->command->info("   ✓ User: {$oldUser->name} | Role: {$newRole} (old:{$oldUser->id} → new:{$newUser->id})");
        }

        // Map old doctors.id → new user id so patient/case doctor columns resolve
        foreach ($oldDoctorRecords as $oldDoctorRecord) {
            if (isset($this->userIdMap[$oldDoctorRecord->user_id])) {
                $this->doctorIdMap[$oldDoctorRecord->id] = $this->userIdMap[$oldDoctorRecord->user_id];
            }
        }
    }

    /**
     * Map old role_id to new Spatie role name.
     * 
     * Old roles:
     *   1 = admin
     *   2 = doctor
     *   3 = secretary
     *   4 = patient (don't migrate as user)
     *   5 = adminDoctor (super doctor)
     *   6 = secretary (alternative)
     */
    private function mapOldRoleToNew(?int $roleId): ?string
    {
        return match ($roleId) {
            5 => 'clinic_super_doctor',  // adminDoctor
            2, 4 => 'doctor',             // doctor (role_id 2 or 4)
            3, 6 => 'secretary',          // secretary
            default => null,
        };
    }

    /**
     * Check whether a table exists in the old database.
     */
    private function oldTableExists(string $table): bool
    {
        if (empty($this->oldTables)) {
            // getTableListing() spans every schema the user can see, so read
            // information_schema directly and stay inside the old database.
            $connection = DB::connection($this->oldDb);

            $this->oldTables = array_map('strtolower', $connection
                ->table('information_schema.tables')
                ->where('table_schema', $connection->getDatabaseName())
                ->pluck('table_name')
                ->toArray());
        }

        return in_array(strtolower($table), $this->oldTables, true);
    }

    /**
     * The user every orphan record falls back to (first migrated staff member).
     */
    private function fallbackUserId(): ?int
    {
        if ($this->fallbackUserId === null) {
            $this->fallbackUserId = User::query()->orderBy('id')->value('id');
        }

        return $this->fallbackUserId;
    }

    /**
     * Rebuild staff accounts when the old dump has no `users` table.
     *
     * Doctors and secretaries carry their own name + old user_id, which is enough
     * to keep cases.user_id / patients.doctor_id lookups resolving. Passwords are
     * not recoverable here, so everyone gets the default one and must reset.
     *
     * The clinic's lowest-id doctor becomes clinic_super_doctor, the rest doctors.
     */
    private function migrateUsersFromStaffTables(): void
    {
        $oldDoctors = DB::connection($this->oldDb)
            ->table('doctors')
            ->where('clinics_id', $this->oldClinicId)
            ->orderBy('id')
            ->get();

        if ($oldDoctors->isEmpty()) {
            $this->command->warn('   ⚠ No doctors found for this clinic');
        }

        $isFirst = true;
        foreach ($oldDoctors as $oldDoctor) {
            $role = $isFirst ? 'clinic_super_doctor' : 'doctor';
            $isFirst = false;

            $newUserId = $this->createStaffUser(
                $oldDoctor->name,
                'old_d' . $oldDoctor->id,
                $oldDoctor->created_at,
                $oldDoctor->updated_at,
                $role
            );

            $this->doctorIdMap[$oldDoctor->id] = $newUserId;
            if (!isset($this->userIdMap[$oldDoctor->user_id])) {
                $this->userIdMap[$oldDoctor->user_id] = $newUserId;
            }

            $this->command->info("   ✓ Doctor: {$oldDoctor->name} | Role: {$role} (doctor:{$oldDoctor->id} → new:{$newUserId})");
        }

        if (!$this->oldTableExists('secretaries')) {
            return;
        }

        $oldSecretaries = DB::connection($this->oldDb)
            ->table('secretaries')
            ->where('clinics_id', $this->oldClinicId)
            ->orderBy('id')
            ->get();

        foreach ($oldSecretaries as $oldSecretary) {
            $newUserId = $this->createStaffUser(
                $oldSecretary->name,
                'old_s' . $oldSecretary->id,
                $oldSecretary->created_at,
                $oldSecretary->updated_at,
                'secretary'
            );

            if (!isset($this->userIdMap[$oldSecretary->user_id])) {
                $this->userIdMap[$oldSecretary->user_id] = $newUserId;
            }

            $this->command->info("   ✓ Secretary: {$oldSecretary->name} (secretary:{$oldSecretary->id} → new:{$newUserId})");
        }
    }

    /**
     * Insert one staff user with a placeholder phone (users.phone is unique and NOT NULL).
     */
    private function createStaffUser(string $name, string $phone, $createdAt, $updatedAt, string $role): int
    {
        $userId = DB::table('users')->insertGetId([
            'name' => $name,
            'email' => null,
            'phone' => $phone,
            'password' => Hash::make('12345678'),
            'is_active' => true,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ]);

        User::find($userId)->assignRole($role);

        return $userId;
    }

    /**
     * Migrate this clinic's patients from old DB.
     *
     * A patient belongs to the clinic through patients.clinics_id. The DoctorPatient pivot
     * (older dumps) can also link a patient to one of the clinic's doctors, so both are taken.
     * In newer dumps the pivot only covers a handful of patients, so it must never be the
     * only source (clinic 139: 8 linked vs 1453 by clinics_id).
     *
     * patients.phone is not unique in the new schema, so phones are copied verbatim.
     * patients.is_deleted is ignored: it is 1 on live patients too; deleted_at is the soft delete.
     */
    private function migratePatients(): void
    {
        $this->command->info('🏥 Migrating patients...');

        $old = DB::connection($this->oldDb);

        // old patient id => old doctors.id, from the pivot (first link wins)
        $pivotDoctorByPatient = [];
        if ($this->oldTableExists('DoctorPatient')) {
            $clinicDoctorIds = $old->table('doctors')->where('clinics_id', $this->oldClinicId)->pluck('id')->all();

            if ($clinicDoctorIds) {
                foreach ($old->table('DoctorPatient')->whereIn('doctors_id', $clinicDoctorIds)->orderBy('id')->get(['doctors_id', 'patients_id']) as $link) {
                    $pivotDoctorByPatient[$link->patients_id] ??= $link->doctors_id;
                }
            }
        }

        $query = $old->table('patients')->where(function ($q) use ($pivotDoctorByPatient) {
            $q->where('clinics_id', $this->oldClinicId);
            if ($pivotDoctorByPatient) {
                $q->orWhereIn('id', array_keys($pivotDoctorByPatient));
            }
        });

        $this->oldPatientQuery = clone $query;

        $total = (clone $query)->count();
        $this->command->info("   Found {$total} patients for clinic {$this->oldClinicId}");

        $migrated = 0;
        $failed = 0;

        $query->chunkById(500, function ($oldPatients) use ($pivotDoctorByPatient, &$migrated, &$failed, $total) {
            foreach ($oldPatients as $oldPatient) {
                // patients.doctor_id references old doctors.id (older dumps: sometimes users.id)
                $newDoctorId = $this->doctorIdMap[$oldPatient->doctor_id ?? 0]
                    ?? $this->doctorIdMap[$pivotDoctorByPatient[$oldPatient->id] ?? 0]
                    ?? $this->userIdMap[$oldPatient->doctor_id ?? 0]
                    ?? null;

                try {
                    $newPatient = Patient::withoutEvents(function () use ($oldPatient, $newDoctorId) {
                        return Patient::create([
                            'name' => $oldPatient->name,
                            'age' => $oldPatient->age,
                            'doctor_id' => $newDoctorId,
                            'phone' => $oldPatient->phone,
                            'systemic_conditions' => $oldPatient->systemic_conditions,
                            'sex' => $this->mapOldSex($oldPatient->sex),
                            'address' => $oldPatient->address,
                            'notes' => $oldPatient->notes,
                            'birth_date' => $oldPatient->birth_date,
                            'rx_id' => $oldPatient->rx_id ?? null,
                            'note' => $oldPatient->note ?? null,
                            'identifier' => $oldPatient->identifier ?? null,
                            'qr_code' => trim($oldPatient->qr_code ?? '') ?: null,
                            'credit_balance' => $oldPatient->credit_balance ?? null,
                            'credit_balance_add_at' => $oldPatient->credit_balance_add_at ?? null,
                            'tooth_details' => !empty($oldPatient->tooth_parts) ? $this->convertToothParts($oldPatient->tooth_parts) : null,
                            'public_token' => Str::uuid()->toString(),
                        ]);
                    });

                    // clinic_id is not fillable on Patient, so it is set after create
                    $newPatient->clinic_id = $oldPatient->clinics_id ?? $this->oldClinicId;
                    $newPatient->created_at = $oldPatient->created_at;
                    $newPatient->updated_at = $oldPatient->updated_at;
                    $newPatient->deleted_at = $oldPatient->deleted_at ?? null;
                    $newPatient->saveQuietly();

                    $this->patientIdMap[$oldPatient->id] = $newPatient->id;
                    $this->patientCreatedAt[$oldPatient->id] = $oldPatient->created_at;
                    $migrated++;
                } catch (\Exception $e) {
                    $failed++;
                    $this->command->error("   ✗ Patient: {$oldPatient->name} (old:{$oldPatient->id}) - " . $e->getMessage());
                }
            }

            $this->command->info("   … {$migrated}/{$total} patients migrated");
        });

        $this->command->info("   ✓ Migrated {$migrated} patients" . ($failed ? ", {$failed} failed" : ''));
    }

    /**
     * Migrate this clinic's reservations (appointments) from old DB.
     *
     * Old reservations have the new columns already, and belong to the clinic through
     * reservations.clinics_id. doctor_id is the old doctors.id; a reservation without a
     * doctor stays without one, as in the old app. Rows are inserted directly: copied
     * history gets no creator, no embeddings and no new-reservation events.
     */
    private function migrateReservations(): void
    {
        $this->command->info('📅 Migrating reservations...');

        $query = DB::connection($this->oldDb)->table('reservations')->where('clinics_id', $this->oldClinicId);

        $total = (clone $query)->count();
        $this->command->info("   Found {$total} reservations for clinic {$this->oldClinicId}");

        $skipped = 0;
        $query->chunkById(1000, function ($oldReservations) use (&$skipped) {
            $rows = [];
            foreach ($oldReservations as $oldReservation) {
                $newPatientId = $this->patientIdMap[$oldReservation->patient_id] ?? null;
                if (!$newPatientId) {
                    $skipped++;
                    $this->command->warn("   ⚠ Reservation old:{$oldReservation->id} skipped: patient old:{$oldReservation->patient_id} was not migrated");
                    continue;
                }

                $rows[] = [
                    'patient_id' => $newPatientId,
                    'doctor_id' => $this->doctorIdMap[$oldReservation->doctor_id ?? 0] ?? null,
                    'status_id' => self::RESERVATION_STATUS_MAP[$oldReservation->status_id] ?? 1,
                    'notes' => $oldReservation->notes,
                    'reservation_start_date' => $oldReservation->reservation_start_date,
                    'reservation_end_date' => $oldReservation->reservation_end_date,
                    'reservation_from_time' => $oldReservation->reservation_from_time,
                    'reservation_to_time' => $oldReservation->reservation_to_time,
                    'is_waiting' => (bool) $oldReservation->is_waiting,
                    'created_at' => $oldReservation->created_at,
                    'updated_at' => $oldReservation->updated_at,
                    'deleted_at' => $oldReservation->deleted_at,
                ];
            }

            if ($rows) {
                DB::table('reservations')->insert($rows);
                $this->reservationCount += count($rows);
            }
        });

        $this->command->info("   ✓ Migrated {$this->reservationCount} reservations" . ($skipped ? ", {$skipped} skipped" : ''));
    }

    /**
     * Migrate cases from old DB.
     *
     * Old: cases (patient_id, case_categores_id, notes, status_id, user_id, price, tooth_num, root_stuffing, is_paid)
     * New: cases (patient_id, doctor_id, case_categores_id, notes, status_id, price, tooth_num, root_stuffing, is_paid)
     * 
     * doctor_id comes from CaseDoctor table in old DB.
     */
    private function migrateCases(): void
    {
        $this->command->info('📋 Migrating cases...');

        // Get all cases for patients we already migrated
        $oldPatientIds = array_keys($this->patientIdMap);

        if (empty($oldPatientIds)) {
            $this->command->warn('   ⚠ No patients migrated, skipping cases');
            return;
        }

        // CaseDoctor is tiny next to cases, so preload it instead of querying per case
        $caseDoctorMap = [];
        if ($this->oldTableExists('CaseDoctor')) {
            $caseDoctorMap = DB::connection($this->oldDb)
                ->table('CaseDoctor')
                ->pluck('doctors_id', 'cases_id')
                ->toArray();
        }

        $defaultDoctorId = $this->fallbackUserId();
        $migrated = 0;

        DB::connection($this->oldDb)
            ->table('cases')
            ->whereIn('patient_id', $oldPatientIds)
            ->orderBy('id')
            ->chunk(500, function ($oldCases) use ($caseDoctorMap, $defaultDoctorId, &$migrated) {
        foreach ($oldCases as $oldCase) {
            // Map patient_id
            $newPatientId = $this->patientIdMap[$oldCase->patient_id] ?? null;
            if (!$newPatientId) {
                $this->command->warn("   ⚠ Skipping case {$oldCase->id}: patient not mapped");
                continue;
            }

            // Map case category (cases.case_categores_id is nullable, so a missing one stays empty
            // instead of silently becoming some other category)
            $newCaseCategoryId = $this->mapCaseCategory($oldCase->case_categores_id);
            if (!$newCaseCategoryId && $oldCase->case_categores_id) {
                $this->command->warn("   ⚠ Case {$oldCase->id}: category {$oldCase->case_categores_id} not found in old DB, left empty");
            }

            // Map status
            $newStatusId = $this->statusIdMap[$oldCase->status_id] ?? null;
            if (!$newStatusId) {
                $this->command->warn("   ⚠ Case {$oldCase->id}: status not mapped, using first available");
                $newStatusId = Status::first()?->id;
                if (!$newStatusId) {
                    $this->command->warn("   ⚠ Skipping case {$oldCase->id}: no status available");
                    continue;
                }
            }

            // cases.doctor_id references old doctors.id and is the doctor the old app shows.
            // CaseDoctor only covers a handful of cases, so it is a fallback, not the source.
            $newDoctorId = isset($oldCase->doctor_id) ? ($this->doctorIdMap[$oldCase->doctor_id] ?? null) : null;

            // Fallback: CaseDoctor.doctors_id (also references old doctors.id)
            if (!$newDoctorId && isset($caseDoctorMap[$oldCase->id])) {
                $newDoctorId = $this->doctorIdMap[$caseDoctorMap[$oldCase->id]] ?? null;
            }

            // Fallback: use user_id from case if CaseDoctor not found
            if (!$newDoctorId && $oldCase->user_id) {
                $newDoctorId = $this->userIdMap[$oldCase->user_id] ?? null;
            }

            // Final fallback: use first user
            if (!$newDoctorId) {
                $newDoctorId = $defaultDoctorId;
            }

            // withoutEvents, like patients and bills above: CaseModel::created queues an
            // app()->terminating() callback per case, so a full migration would pile up
            // thousands of them and fire CaseCreated automations once tenancy has already
            // been torn down - messaging real patients off historical data.
            $newCase = CaseModel::withoutEvents(function () use ($oldCase, $newPatientId, $newDoctorId, $newCaseCategoryId, $newStatusId) {
                return CaseModel::create([
                    'patient_id' => $newPatientId,
                    'doctor_id' => $newDoctorId,
                    'case_categores_id' => $newCaseCategoryId,
                    'notes' => $oldCase->notes,
                    'status_id' => $newStatusId,
                    'price' => $oldCase->price,
                    'tooth_num' => $oldCase->tooth_num,
                    'root_stuffing' => $oldCase->root_stuffing,
                    'is_paid' => $oldCase->is_paid ?? false,
                    'item_cost' => $oldCase->item_cost ?? 0,
                ]);
            });

            // Preserve original timestamps and soft delete status
            $newCase->created_at = $oldCase->created_at;
            $newCase->updated_at = $oldCase->updated_at;
            $newCase->deleted_at = $oldCase->deleted_at ?? null;
            $newCase->saveQuietly();

            $this->caseIdMap[$oldCase->id] = $newCase->id;
            $this->caseOwnerMap[$oldCase->id] = ['patient_id' => $newPatientId, 'doctor_id' => $newDoctorId, 'created_at' => $oldCase->created_at];
            $migrated++;
        }

                $this->command->info("   … {$migrated} cases migrated");
            });

        $this->command->info("   ✓ Migrated {$migrated} cases");
    }

    /**
     * Migrate sessions from old DB → notes in new DB.
     * 
     * Old: sessions (id, note, case_id, date)
     * New: notes (noteable_id, noteable_type, content, created_by) - polymorphic to CaseModel
     */
    private function migrateSessions(): void
    {
        $this->command->info('📝 Migrating sessions → notes...');

        $oldCaseIds = array_keys($this->caseIdMap);

        if (empty($oldCaseIds)) {
            $this->command->warn('   ⚠ No cases migrated, skipping sessions/notes');
            return;
        }

        $fallbackCreatedBy = $this->fallbackUserId();
        $count = 0;

        DB::connection($this->oldDb)
            ->table('sessions')
            ->whereIn('case_id', $oldCaseIds)
            ->orderBy('id')
            ->chunk(500, function ($oldSessions) use ($fallbackCreatedBy, &$count) {
        foreach ($oldSessions as $oldSession) {
            $newCaseId = $this->caseIdMap[$oldSession->case_id] ?? null;
            if (!$newCaseId) {
                continue;
            }

            // Old sessions have no author, so credit the case's doctor
            $createdBy = $this->caseOwnerMap[$oldSession->case_id]['doctor_id'] ?? $fallbackCreatedBy;

            $content = $oldSession->note ?? '';
            if (empty(trim($content))) {
                $content = '(session without notes)';
            }

            $note = Note::create([
                'noteable_id' => $newCaseId,
                'noteable_type' => CaseModel::class,
                'content' => $content,
                'created_by' => $createdBy,
            ]);

            // Preserve original date and soft delete status
            if ($oldSession->date) {
                $note->created_at = $oldSession->date;
                $note->updated_at = $oldSession->date;
            }
            $note->deleted_at = $oldSession->deleted_at ?? null;
            if ($note->isDirty()) {
                $note->saveQuietly();
            }

            $count++;
        }
            });

        $this->command->info("   ✓ Migrated {$count} sessions → notes");
    }

    /**
     * Migrate the bills of the migrated cases.
     *
     * Old: bills (billable_id, billable_type, price, PaymentDate, is_paid, use_credit)
     * New: bills (patient_id, billable_id, billable_type, is_paid, price, doctor_id, bill_date)
     */
    private function migrateBills(): void
    {
        $this->command->info('💰 Migrating bills...');

        // The old table holds every clinic's bills (millions of rows), so read only the bills
        // of the migrated cases, through bills_billable_index, instead of paging through it all.
        // billable_type LIKE matches case-insensitively, as the old app's morph lookup did.
        $oldBills = [];
        foreach (array_chunk(array_keys($this->caseIdMap), 1000) as $oldCaseIds) {
            $rows = DB::connection($this->oldDb)
                ->table('bills')
                ->whereIn('billable_id', $oldCaseIds)
                ->where('billable_type', 'like', '%Case%')
                ->get();

            foreach ($rows as $row) {
                $oldBills[$row->id] = $row;
            }
        }

        // Insert in old id order
        ksort($oldBills);

        $total = count($oldBills);
        $count = 0;

        foreach ($oldBills as $oldBill) {
            $newCaseId = $this->caseIdMap[$oldBill->billable_id];
            // Patient/doctor were recorded while migrating the case
            $owner = $this->caseOwnerMap[$oldBill->billable_id];

            $bill = Bill::withoutEvents(function () use ($oldBill, $owner, $newCaseId) {
                return Bill::create([
                    'patient_id' => $owner['patient_id'],
                    'billable_id' => $newCaseId,
                    'billable_type' => CaseModel::class,
                    'price' => $oldBill->price,
                    'doctor_id' => $owner['doctor_id'],
                    'use_credit' => (bool) ($oldBill->use_credit ?? false),
                    // PaymentDate is the payment date reports bucket by (COALESCE(bill_date, created_at))
                    'bill_date' => $oldBill->PaymentDate,
                ]);
            });

            // is_paid is not fillable on Bill, so it is set after create.
            // Every old bill is a payment received: the old app adds up every non-deleted bill
            // as paid and never reads bills.is_paid. Copying is_paid is wrong both ways: most
            // clinics left it at its default 0 (that marked almost all payments unpaid), and
            // even in clinic 139, which sets it, "sum of all live bills >= price" reproduces the
            // old cases.is_paid on more cases than "sum of is_paid=1 bills" does.
            $bill->is_paid = true;

            // Preserve timestamps and soft delete status (the old app leaves deleted bills out)
            $bill->created_at = $oldBill->created_at;
            $bill->updated_at = $oldBill->updated_at;
            $bill->deleted_at = $oldBill->deleted_at ?? null;
            $bill->saveQuietly();

            $count++;
            if ($count % 500 === 0) {
                $this->command->info("   … {$count}/{$total} bills migrated");
            }
        }

        $this->command->info("   ✓ Migrated {$count} bills");
    }

    /**
     * Migrate images from old DB.
     * 
     * Old: images (image_url, imageable_id, imageable_type, descrption)
     * New: images (path, disk, type, imageable_id, imageable_type, alt_text)
     */
    private function migrateImages(): void
    {
        $this->command->info('🖼️ Migrating images...');

        $oldImages = DB::connection($this->oldDb)->table('images')->orderBy('id')->get();

        $count = 0;
        $skippedOlder = 0;
        foreach ($oldImages as $oldImage) {
            $newImageableId = null;
            $newImageableType = null;
            $ownerCreatedAt = null;

            // Map imageable_type and imageable_id. Old types are inconsistently
            // cased ('App\\Models\\patients', 'App\\Models\\Cases'), so compare lowercased.
            $oldImageableType = strtolower($oldImage->imageable_type);

            // The short type names the app writes and reads ('Patient', 'Case'): the patient's
            // photos and a case's images are looked up by exactly these, so an image stored as
            // App\Models\Patient or App\Models\CaseModel would never show
            if (str_contains($oldImageableType, 'patient')) {
                $newImageableId = $this->patientIdMap[$oldImage->imageable_id] ?? null;
                $newImageableType = 'Patient';
                $ownerCreatedAt = $this->patientCreatedAt[$oldImage->imageable_id] ?? null;
            } elseif (str_contains($oldImageableType, 'case')) {
                $newImageableId = $this->caseIdMap[$oldImage->imageable_id] ?? null;
                $newImageableType = 'Case';
                $ownerCreatedAt = $this->caseOwnerMap[$oldImage->imageable_id]['created_at'] ?? null;
            }

            if (!$newImageableId || !$newImageableType) {
                continue;
            }

            // The old app reused case ids, so some old images point at an id that now belongs
            // to another clinic's later case (clinic 139: 24 case images from 2022-2025, all
            // months older than the case). An image older than its owner is not the owner's.
            if ($this->isOlderThanOwner($oldImage->created_at, $ownerCreatedAt)) {
                $skippedOlder++;
                continue;
            }

            $image = Image::create([
                // The old app's files are copied into the tenant's public/images/document/
                // folder (where the new app keeps uploaded documents); image_url is a bare name
                'path' => self::OLD_IMAGE_FOLDER . basename($oldImage->image_url),
                'disk' => 'public',
                'type' => 'general',
                'imageable_id' => $newImageableId,
                'imageable_type' => $newImageableType,
                'alt_text' => $oldImage->descrption,
            ]);

            // Preserve original timestamps
            $image->created_at = $oldImage->created_at;
            $image->updated_at = $oldImage->updated_at;
            $image->saveQuietly();

            $count++;
        }

        $this->command->info("   ✓ Migrated {$count} images");
        if ($skippedOlder) {
            $this->command->warn("   ⚠ Skipped {$skippedOlder} images older than their case/patient (a reused old id, not this clinic's)");
        }
    }

    /**
     * Whether a record was created more than a day before the record it is attached to.
     */
    private function isOlderThanOwner($createdAt, $ownerCreatedAt): bool
    {
        return $createdAt && $ownerCreatedAt
            && strtotime($createdAt) < strtotime($ownerCreatedAt) - 86400;
    }

    /**
     * Recount this clinic's data in the old DB, independently of the id maps, and compare
     * it with what was written, so a run that lost or changed data shows up right away.
     * Returns false on any mismatch.
     */
    private function verifyMigration(): bool
    {
        $this->command->info('');
        $this->command->info('🔎 Verifying migrated data against the old DB...');

        if (!$this->oldPatientQuery) {
            $this->command->warn('   ⚠ No patients were selected, nothing to verify');
            return true;
        }

        $old = DB::connection($this->oldDb);

        // Old side: the clinic's patients → their cases → bills / sessions / images
        $oldPatients = fn () => clone $this->oldPatientQuery;
        $oldCases = fn () => $old->table('cases')->whereIn('patient_id', $oldPatients()->select('id'));
        $oldBills = fn () => $old->table('bills')->where('billable_type', 'like', '%Case%')->whereIn('billable_id', $oldCases()->select('id'));
        $newBills = fn () => DB::table('bills')->where('billable_type', CaseModel::class);
        $oldReservations = fn () => $old->table('reservations')->where('clinics_id', $this->oldClinicId);
        // Images of the clinic's patients/cases, leaving out ones older than their owner (see migrateImages)
        $oldImages = fn (string $ownerTable, string $type, $owners) => $old->table('images as i')
            ->join("{$ownerTable} as o", 'o.id', '=', 'i.imageable_id')
            ->where('i.imageable_type', 'like', $type)
            ->whereIn('o.id', $owners->select('id'))
            ->where(fn ($q) => $q->whereNull('i.created_at')->orWhereNull('o.created_at')
                ->orWhereRaw('i.created_at >= o.created_at - INTERVAL 1 DAY'))
            ->count();

        $rows = [];
        $check = function (string $label, $oldValue, $newValue, bool $money = false) use (&$rows) {
            $format = fn ($v) => $money ? number_format((float) $v) : (string) (int) $v;
            $ok = round((float) $oldValue, 2) === round((float) $newValue, 2);
            $rows[] = [$label, $format($oldValue), $format($newValue), $ok ? '✓' : '✗'];
            return $ok;
        };

        $results = [
            $check('Patients (all)', $oldPatients()->count(), DB::table('patients')->count()),
            $check('Patients (deleted)', $oldPatients()->whereNotNull('deleted_at')->count(), DB::table('patients')->whereNotNull('deleted_at')->count()),
            $check('Patient credit balance', $oldPatients()->sum('credit_balance'), DB::table('patients')->sum('credit_balance'), true),
            $check('Cases (all)', $oldCases()->count(), DB::table('cases')->count()),
            $check('Cases (deleted)', $oldCases()->whereNotNull('deleted_at')->count(), DB::table('cases')->whereNotNull('deleted_at')->count()),
            $check('Case prices (live cases)', $oldCases()->whereNull('deleted_at')->sum('price'), DB::table('cases')->whereNull('deleted_at')->sum('price'), true),
            $check('Paid cases (live)', $oldCases()->whereNull('deleted_at')->where('is_paid', 1)->count(), DB::table('cases')->whereNull('deleted_at')->where('is_paid', 1)->count()),
            $check('Bills (all)', $oldBills()->count(), $newBills()->count()),
            $check('Bills (deleted)', $oldBills()->whereNotNull('deleted_at')->count(), $newBills()->whereNotNull('deleted_at')->count()),
            $check('Payments (live bills)', $oldBills()->whereNull('deleted_at')->sum('price'), $newBills()->whereNull('deleted_at')->where('is_paid', 1)->sum('price'), true),
            $check('Payments from credit (live)', $oldBills()->whereNull('deleted_at')->where('use_credit', 1)->sum('price'), $newBills()->whereNull('deleted_at')->where('use_credit', 1)->sum('price'), true),
            $check('Payments (deleted bills)', $oldBills()->whereNotNull('deleted_at')->sum('price'), $newBills()->whereNotNull('deleted_at')->sum('price'), true),
            $check('Sessions → notes', $old->table('sessions')->whereIn('case_id', $oldCases()->select('id'))->count(), DB::table('notes')->count()),
            $check('Images', $oldImages('patients', '%patient%', $oldPatients()) + $oldImages('cases', '%case%', $oldCases()), DB::table('images')->count()),
            $check('Reservations (all)', $oldReservations()->count(), DB::table('reservations')->count()),
            $check('Reservations (deleted)', $oldReservations()->whereNotNull('deleted_at')->count(), DB::table('reservations')->whereNotNull('deleted_at')->count()),
            $check('Reservations visited → Completed', $oldReservations()->where('status_id', 2)->count(), DB::table('reservations')->where('status_id', 3)->count()),
            $check('Reservations with a doctor', $oldReservations()->whereNotNull('doctor_id')->count(), DB::table('reservations')->whereNotNull('doctor_id')->count()),
            $check('Reservations waiting list', $oldReservations()->where('is_waiting', 1)->count(), DB::table('reservations')->where('is_waiting', 1)->count()),
        ];

        // Payments per doctor: a case's bills follow the case's doctor (old cases.doctor_id)
        $oldByDoctor = [];
        foreach ($old->table('bills')->join('cases', 'cases.id', '=', 'bills.billable_id')
                     ->where('bills.billable_type', 'like', '%Case%')
                     ->whereIn('cases.patient_id', $oldPatients()->select('id'))
                     ->whereNull('bills.deleted_at')
                     ->groupBy('cases.doctor_id')
                     ->selectRaw('cases.doctor_id, SUM(bills.price) AS total')
                     ->get() as $row) {
            $newDoctorId = $this->doctorIdMap[$row->doctor_id] ?? null;
            if ($newDoctorId) {
                $oldByDoctor[$newDoctorId] = ($oldByDoctor[$newDoctorId] ?? 0) + $row->total;
            }
        }
        $newByDoctor = $newBills()->whereNull('deleted_at')->groupBy('doctor_id')
            ->selectRaw('doctor_id, SUM(price) AS total')->pluck('total', 'doctor_id');
        $doctorNames = User::whereIn('id', array_keys($oldByDoctor))->pluck('name', 'id');
        foreach ($oldByDoctor as $newDoctorId => $total) {
            $results[] = $check('  Payments of ' . ($doctorNames[$newDoctorId] ?? "user {$newDoctorId}"), $total, $newByDoctor[$newDoctorId] ?? 0, true);
        }

        if ($expenseTable = $this->oldExpenseTable()) {
            $oldExpenses = fn () => $old->table($expenseTable)->where('clinics_id', $this->oldClinicId);
            $newTotal = 'price * COALESCE(quantity, 1)';
            $results[] = $check('Expenses (count)', $oldExpenses()->count(), DB::table('clinic_expenses')->count());
            $results[] = $check('Expenses (total)', $oldExpenses()->sum('price'), DB::table('clinic_expenses')->sum(DB::raw($newTotal)), true);
            $results[] = $check('Expenses (paid)', $oldExpenses()->where('is_paid', 1)->sum('price'), DB::table('clinic_expenses')->where('is_paid', 1)->sum(DB::raw($newTotal)), true);
        }

        // Rows pointing at nothing would break pages in the new app
        $orphans = DB::table('bills')->leftJoin('cases', 'cases.id', '=', 'bills.billable_id')->whereNull('cases.id')->count()
            + DB::table('cases')->leftJoin('patients', 'patients.id', '=', 'cases.patient_id')->whereNull('patients.id')->count()
            + DB::table('notes')->leftJoin('cases', 'cases.id', '=', 'notes.noteable_id')->whereNull('cases.id')->count()
            + DB::table('cases')->whereNotNull('doctor_id')->whereNotIn('doctor_id', DB::table('users')->select('id'))->count()
            + DB::table('reservations')->leftJoin('patients', 'patients.id', '=', 'reservations.patient_id')->whereNull('patients.id')->count();
        $results[] = $check('Orphan rows (bill/case/note/doctor/reservation)', 0, $orphans);

        $this->command->table(['Check', 'Old DB', 'New tenant', ''], $rows);

        return !in_array(false, $results, true);
    }

    /**
     * The old table holding this clinic's expenses: conjugationsv3, or the older
     * conjugations table for clinics that never moved to v3 (clinic 139: v3 has 0 rows,
     * conjugations 78). Null when neither has any.
     */
    private function oldExpenseTable(): ?string
    {
        foreach (['conjugationsv3', 'conjugations'] as $table) {
            if ($this->oldTableExists($table)
                && DB::connection($this->oldDb)->table($table)->where('clinics_id', $this->oldClinicId)->exists()) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Migrate conjugations_categories → clinic_expense_categories.
     *
     * Old: conjugations_categories (id, name, doctors_id, clinic_id)
     * New: clinic_expense_categories (id, name, description, is_active, creator_id, updator_id)
     *
     * Note: Categories can be shared across clinics in the old system.
     * We migrate only the categories that are ACTUALLY USED by this clinic's expenses.
     */
    private function migrateExpenseCategories(): void
    {
        $this->command->info('📂 Migrating expense categories (conjugations_categories)...');

        $expenseTable = $this->oldExpenseTable();
        if (!$expenseTable || !$this->oldTableExists('conjugations_categories')) {
            $this->command->warn('   ⚠ No old expenses for this clinic, skipping expense categories');
            return;
        }

        // Get category IDs that are actually used by this clinic's expenses
        $usedCategoryIds = DB::connection($this->oldDb)
            ->table($expenseTable)
            ->where('clinics_id', $this->oldClinicId)
            ->whereNotNull('conjugations_categories_id')
            ->pluck('conjugations_categories_id')
            ->unique()
            ->toArray();

        if (empty($usedCategoryIds)) {
            $this->command->warn('   ⚠ No expense categories used by this clinic');
            return;
        }

        $this->command->info("   Found " . count($usedCategoryIds) . " categories used by clinic expenses");

        // Get these categories (they might belong to different clinics in old system)
        $oldCategories = DB::connection($this->oldDb)
            ->table('conjugations_categories')
            ->whereIn('id', $usedCategoryIds)
            ->get();

        if ($oldCategories->isEmpty()) {
            $this->command->warn('   ⚠ Could not find category details');
            return;
        }

        foreach ($oldCategories as $oldCategory) {
            $creatorId = null;
            // Map old doctors_id → old doctor record → old user_id → new user_id
            if ($oldCategory->doctors_id) {
                $oldDoctorRecord = DB::connection($this->oldDb)
                    ->table('doctors')
                    ->where('id', $oldCategory->doctors_id)
                    ->first();

                if ($oldDoctorRecord && isset($this->userIdMap[$oldDoctorRecord->user_id])) {
                    $creatorId = $this->userIdMap[$oldDoctorRecord->user_id];
                }
            }

            // Fallback to first user if no creator found
            if (!$creatorId) {
                $creatorId = User::first()?->id;
            }

            $newCategory = ClinicExpenseCategory::withoutEvents(function () use ($oldCategory, $creatorId) {
                return ClinicExpenseCategory::create([
                    'name' => $oldCategory->name,
                    'description' => null,
                    'is_active' => true,
                    'creator_id' => $creatorId,
                    'updator_id' => $creatorId,
                ]);
            });

            // Preserve original timestamps
            $newCategory->created_at = $oldCategory->created_at;
            $newCategory->updated_at = $oldCategory->updated_at;
            $newCategory->saveQuietly();

            $this->expenseCategoryIdMap[$oldCategory->id] = $newCategory->id;
            $this->command->info("   ✓ Expense Category: {$oldCategory->name} (old:{$oldCategory->id} → new:{$newCategory->id})");
        }
    }

    /**
     * Migrate conjugationsv3 (or conjugations) → clinic_expenses.
     *
     * Old: conjugationsv3 (id, name, quantity, conjugations_categories_id, clinics_id, date, price, is_paid, doctor_id)
     * New: clinic_expenses (id, name, quantity, clinic_expense_category_id, date, price, is_paid, doctor_id, creator_id, updator_id)
     *
     * Old price is the line total (the old app sums price alone); the new app totals
     * price × quantity. See expensePriceAndQuantity().
     */
    private function migrateExpenses(): void
    {
        $expenseTable = $this->oldExpenseTable();
        $this->command->info('💸 Migrating expenses (' . ($expenseTable ?? 'none') . ')...');

        if (!$expenseTable) {
            $this->command->warn('   ⚠ No old expenses for this clinic, skipping expenses');
            return;
        }

        $oldExpenses = DB::connection($this->oldDb)
            ->table($expenseTable)
            ->where('clinics_id', $this->oldClinicId)
            ->orderBy('id')
            ->get();

        $count = 0;
        foreach ($oldExpenses as $oldExpense) {
            // Map category
            $newCategoryId = null;
            if ($oldExpense->conjugations_categories_id) {
                $newCategoryId = $this->expenseCategoryIdMap[$oldExpense->conjugations_categories_id] ?? null;
            }

            // Map doctor_id
            $newDoctorId = null;
            if ($oldExpense->doctor_id) {
                // Old doctor_id in conjugationsv3 might reference doctors.id or users.id
                // Try doctors table first
                $oldDoctorRecord = DB::connection($this->oldDb)
                    ->table('doctors')
                    ->where('id', $oldExpense->doctor_id)
                    ->first();

                if ($oldDoctorRecord && isset($this->userIdMap[$oldDoctorRecord->user_id])) {
                    $newDoctorId = $this->userIdMap[$oldDoctorRecord->user_id];
                } elseif (isset($this->userIdMap[$oldExpense->doctor_id])) {
                    // Fallback: maybe it references users directly
                    $newDoctorId = $this->userIdMap[$oldExpense->doctor_id];
                }
            }

            [$name, $price, $quantity] = $this->expensePriceAndQuantity($oldExpense);

            $expense = ClinicExpense::withoutEvents(function () use ($oldExpense, $newCategoryId, $newDoctorId, $name, $price, $quantity) {
                return ClinicExpense::create([
                    'name' => $name,
                    'quantity' => $quantity,
                    'clinic_expense_category_id' => $newCategoryId,
                    'date' => $oldExpense->date,
                    'price' => $price,
                    'is_paid' => $oldExpense->is_paid ?? false,
                    'doctor_id' => $newDoctorId,
                    'creator_id' => $newDoctorId,
                    'updator_id' => $newDoctorId,
                ]);
            });

            // Preserve timestamps
            $expense->created_at = $oldExpense->created_at;
            $expense->updated_at = $oldExpense->updated_at;
            $expense->saveQuietly();

            $count++;
        }

        $this->command->info("   ✓ Migrated {$count} expenses");
    }

    /**
     * [name, price, quantity] for the new expense, keeping price × quantity equal to the
     * old line total. Copying price and quantity as they are would multiply the total
     * (clinic 139: 32,054,000 would show as 80,812,000).
     *
     * A total that divides evenly becomes a unit price; otherwise the row keeps the
     * total with quantity 1 and the old quantity moves into the name.
     */
    private function expensePriceAndQuantity(object $oldExpense): array
    {
        $name = $oldExpense->name;
        $total = (float) $oldExpense->price;
        $quantity = (int) ($oldExpense->quantity ?? 1);

        if ($quantity <= 1) {
            return [$name, $total, 1];
        }

        if (fmod($total, $quantity) == 0.0) {
            return [$name, $total / $quantity, $quantity];
        }

        return [trim("{$name} (×{$quantity})"), $total, 1];
    }
}
