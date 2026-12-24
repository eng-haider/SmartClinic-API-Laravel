<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fill patients.qr_code (the number on the patient's printed card) of a clinic that was
 * migrated before OldDatabaseMigrationSeeder copied it.
 *
 * Patient ids changed in the migration, but created_at was kept, so a patient is matched by
 * created_at plus the same name or phone. Anything that does not match exactly one patient is
 * listed and left alone.
 *
 * SAFE TO RUN MULTIPLE TIMES: a patient who already has a qr_code is never changed. Writes go
 * through the query builder: no activity log entries, updated_at stays.
 *
 * Reads the old database through the mysql_old connection (OLD_DB_* in .env).
 *
 * Usage:
 *   php artisan patients:copy-old-qr --tenant=<id> --old-clinic=<old id> --dry-run
 *   php artisan patients:copy-old-qr --tenant=<id> --old-clinic=<old id>
 */
class CopyOldQrCodes extends Command
{
    protected $signature = 'patients:copy-old-qr
                            {--tenant= : Tenant ID}
                            {--old-clinic= : The clinic\'s id in the old database}
                            {--dry-run : Only count, change nothing}';

    protected $description = 'Copy patients\' card numbers (qr_code) from the old database into a migrated clinic';

    public function handle(): int
    {
        $tenant = Tenant::find($this->option('tenant'));
        $oldClinicId = (int) $this->option('old-clinic');
        if (!$tenant || !$oldClinicId) {
            $this->error('Pass an existing --tenant=<id> and --old-clinic=<old id>.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->warn('🔍 DRY RUN — nothing is changed');
        }

        $oldPatients = DB::connection('mysql_old')->table('patients')
            ->where('clinics_id', $oldClinicId)
            ->whereNotNull('qr_code')
            ->where('qr_code', '!=', '')
            ->orderBy('id')
            ->get(['id', 'name', 'phone', 'qr_code', 'created_at']);

        return $tenant->run(function () use ($oldPatients, $dryRun) {
            if (!Schema::hasColumn('patients', 'qr_code')) {
                $this->error('patients.qr_code is missing: run tenants:migrate for this tenant first.');
                return self::FAILURE;
            }

            // Deleted patients too: they can be restored.
            $byCreatedAt = DB::table('patients')->get(['id', 'name', 'phone', 'qr_code', 'created_at'])->groupBy('created_at');

            $filled = 0;
            $already = 0;
            $unmatched = [];

            foreach ($oldPatients as $old) {
                $matches = $byCreatedAt->get($old->created_at, collect())->filter(
                    fn ($new) => $new->name === $old->name || ($old->phone && $new->phone === $old->phone)
                );

                if ($matches->count() !== 1) {
                    $unmatched[] = "old:{$old->id} (qr {$old->qr_code}, {$matches->count()} matches)";
                    continue;
                }

                $new = $matches->first();
                if ((string) $new->qr_code !== '') {
                    $already++;
                    continue;
                }

                if (!$dryRun) {
                    DB::table('patients')->where('id', $new->id)->update(['qr_code' => trim($old->qr_code)]);
                }
                $filled++;
            }

            $this->table(['', 'Patients'], [
                ['With a qr_code in the old database', $oldPatients->count()],
                [$dryRun ? 'To fill' : 'Filled', $filled],
                ['Already had one', $already],
                ['Not matched', count($unmatched)],
            ]);

            foreach (array_slice($unmatched, 0, 20) as $line) {
                $this->warn('  ✗ ' . $line);
            }
            if (count($unmatched) > 20) {
                $this->warn('  … and ' . (count($unmatched) - 20) . ' more');
            }

            return self::SUCCESS;
        });
    }
}
