<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fill patients.qr_code (the number on the patient's printed card) of a clinic that was
 * migrated before OldDatabaseMigrationSeeder copied it.
 *
 * Patient ids changed in the migration, so each patient is matched (see match()) by creation
 * time plus the same name or phone, else by name and phone together. Whoever does not match
 * exactly one patient is listed and left alone.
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

    /** Fewer digits than this are not a phone number that tells patients apart. */
    private const MIN_PHONE_DIGITS = 7;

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

        // Every patient of the clinic, with a code or not: match() has to see namesakes too.
        $old = DB::connection('mysql_old')->table('patients')
            ->where('clinics_id', $oldClinicId)
            ->orderBy('id')
            ->get(['id', 'name', 'phone', 'qr_code', 'created_at']);

        return $tenant->run(function () use ($old, $dryRun) {
            if (!Schema::hasColumn('patients', 'qr_code')) {
                $this->error('patients.qr_code is missing: run tenants:migrate for this tenant first.');
                return self::FAILURE;
            }

            // Deleted patients too: they can be restored.
            $new = DB::table('patients')->orderBy('id')->get(['id', 'name', 'phone', 'qr_code', 'created_at']);

            ['by_time' => $byTime, 'by_name_phone' => $byNamePhone, 'shifts' => $shifts] = self::match($old, $new);

            $this->line("Patients: {$old->count()} in the old database, {$new->count()} in this clinic");
            foreach (array_filter($shifts) as $shift) {
                $this->line(sprintf('Creation times here differ from the old database by %+g h: taken into account', $shift / 3600));
            }

            $withCode = $old->filter(fn ($patient) => trim((string) $patient->qr_code) !== '');
            $filledByTime = 0;
            $filledByNamePhone = 0;
            $already = 0;
            $unmatched = [];

            foreach ($withCode as $patient) {
                $match = $byTime[$patient->id] ?? $byNamePhone[$patient->id] ?? null;

                if (!$match) {
                    $unmatched[] = "old:{$patient->id} (qr {$patient->qr_code})";
                    continue;
                }

                if ((string) $match->qr_code !== '') {
                    $already++;
                    continue;
                }

                if (!$dryRun) {
                    DB::table('patients')->where('id', $match->id)->update(['qr_code' => trim($patient->qr_code)]);
                }
                isset($byTime[$patient->id]) ? $filledByTime++ : $filledByNamePhone++;
            }

            $this->table(['', 'Patients'], [
                ['With a qr_code in the old database', $withCode->count()],
                [$dryRun ? 'To fill' : 'Filled', $filledByTime + $filledByNamePhone],
                ['  matched by creation time', $filledByTime],
                ['  matched by name and phone', $filledByNamePhone],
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

    /**
     * Find which new patient each old patient is.
     *
     * 1. Same creation time, and the same name or phone. All times can be off by the same
     *    few hours, when the clinic's database was exported in one time zone and imported in
     *    another, so that shift is measured first on the patients of rule 2.
     * 2. Same name and phone, when only one patient on each side has them.
     *
     * @param Collection $old every patient of the clinic in the old database (id, name, phone, created_at)
     * @param Collection $new every patient of the new clinic (same columns)
     * @return array{by_time: array<int, object>, by_name_phone: array<int, object>, shifts: list<int>}
     *         new patients by old id, and the accepted time differences (new - old) in seconds
     */
    public static function match(Collection $old, Collection $new): array
    {
        $time = fn ($patient) => $patient->created_at ? strtotime($patient->created_at . ' UTC') : null;
        $name = fn ($patient) => preg_replace('/\s+/u', ' ', trim((string) $patient->name));
        $phone = fn ($patient) => substr(preg_replace('/\D+/', '', (string) $patient->phone), -10);

        $onlyOnes = fn (Collection $patients) => $patients
            ->filter(fn ($patient) => $name($patient) !== '' && strlen($phone($patient)) >= self::MIN_PHONE_DIGITS)
            ->groupBy(fn ($patient) => $name($patient) . '|' . $phone($patient))
            ->filter(fn ($same) => $same->count() === 1)
            ->map(fn ($same) => $same->first());

        $newOnlyOnes = $onlyOnes($new);
        $pairs = $onlyOnes($old)->intersectByKeys($newOnlyOnes);

        // A real shift is shared by many patients (two of them where the clocks change in
        // summer); a patient entered again by hand has a time difference of their own.
        $shifts = $pairs
            ->filter(fn ($patient, $key) => $time($patient) !== null && $time($newOnlyOnes[$key]) !== null)
            ->map(fn ($patient, $key) => $time($newOnlyOnes[$key]) - $time($patient))
            ->countBy()
            ->filter(fn ($count) => $count >= max(3, $pairs->count() * 0.05))
            ->keys()->push(0)->unique()->values()->all();

        $newByTime = $new->filter(fn ($patient) => $time($patient) !== null)->groupBy($time);

        $byTime = [];
        foreach ($old as $patient) {
            if ($time($patient) === null) {
                continue;
            }

            $matches = collect($shifts)
                ->flatMap(fn ($shift) => $newByTime->get($time($patient) + $shift, []))
                ->filter(fn ($other) => ($name($patient) !== '' && $name($other) === $name($patient))
                    || ($phone($patient) !== '' && $phone($other) === $phone($patient)));

            if ($matches->count() === 1) {
                $byTime[$patient->id] = $matches->first();
            }
        }

        // One new patient cannot be two old ones.
        $uses = collect($byTime)->countBy('id');
        $byTime = array_filter($byTime, fn ($patient) => $uses[$patient->id] === 1);

        $byNamePhone = [];
        foreach ($pairs as $key => $patient) {
            if (!isset($byTime[$patient->id]) && !isset($uses[$newOnlyOnes[$key]->id])) {
                $byNamePhone[$patient->id] = $newOnlyOnes[$key];
            }
        }

        return ['by_time' => $byTime, 'by_name_phone' => $byNamePhone, 'shifts' => $shifts];
    }
}
