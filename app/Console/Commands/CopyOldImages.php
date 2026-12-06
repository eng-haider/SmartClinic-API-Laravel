<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Copy a migrated clinic's image files from the old system into its tenant storage.
 *
 * OldDatabaseMigrationSeeder copies the image records, not the files. The old app kept every
 * clinic's images in one public folder, case_photo/ (served at
 * https://smartclinicv5.tctate.com/case_photo/<name>), so this downloads only the files the
 * tenant's images table names, to public/images/document/<name> on the tenant's disk.
 * Records seeded before the seeder added that folder still hold a bare name, and get it here.
 *
 * SAFE TO RUN MULTIPLE TIMES:
 * - Images uploaded in the new app (uuid file names) are never touched.
 * - A file already there is not downloaded again; only image responses are saved.
 * - Path updates go through the query builder: no activity log entries or model events.
 *
 * Usage:
 *   php artisan images:copy-old --tenant=<id> --dry-run   # Count what would be copied
 *   php artisan images:copy-old --tenant=<id>             # Copy
 */
class CopyOldImages extends Command
{
    protected $signature = 'images:copy-old
                            {--tenant= : Tenant ID}
                            {--from=https://smartclinicv5.tctate.com/case_photo/ : Old system URL of the image folder}
                            {--limit=0 : Handle at most this many old images (0 = all)}
                            {--dry-run : Only count, change nothing}';

    protected $description = 'Download a migrated clinic\'s image files from the old system into its storage';

    /** Folder on the tenant's public disk that old image files go to (as in OldDatabaseMigrationSeeder). */
    private const FOLDER = 'images/document/';

    /** File names the new app gives uploads; those images are not the old system's. */
    private const NEW_UPLOAD_NAME = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\./i';

    /** Downloads running at once. */
    private const PARALLEL = 8;

    public function handle(): int
    {
        $tenant = Tenant::find($this->option('tenant'));
        if (!$tenant) {
            $this->error($this->option('tenant') ? "Tenant '{$this->option('tenant')}' not found." : 'Pass --tenant=<id>.');
            return self::FAILURE;
        }

        $from = rtrim($this->option('from'), '/') . '/';
        $limit = (int) $this->option('limit');
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('🔍 DRY RUN — nothing is downloaded or changed');
        }

        return $tenant->run(function () use ($from, $limit, $dryRun) {
            $disk = Storage::disk('public');
            $this->line('Storage folder: ' . $disk->path(self::FOLDER));

            // Old images, with where each file belongs. Deleted images too: they can be restored.
            $old = [];
            foreach (DB::table('images')->orderBy('id')->get(['id', 'path']) as $image) {
                $name = basename($image->path);
                if ($name === '' || preg_match(self::NEW_UPLOAD_NAME, $name)) {
                    continue;
                }

                $old[] = (object) [
                    'id' => $image->id,
                    'name' => $name,
                    'path' => $image->path,
                    'target' => str_contains($image->path, '/') ? $image->path : self::FOLDER . $name,
                ];

                if ($limit && count($old) >= $limit) {
                    break;
                }
            }

            $toDownload = array_values(array_filter($old, fn ($image) => !$disk->exists($image->target)));
            $toRepath = array_filter($old, fn ($image) => $image->path !== $image->target);

            $copied = 0;
            $missing = [];

            if (!$dryRun) {
                foreach (array_chunk($toDownload, self::PARALLEL) as $i => $batch) {
                    $responses = Http::pool(fn (Pool $pool) => array_map(
                        fn ($image) => $pool->as((string) $image->id)->connectTimeout(15)->timeout(60)
                            ->get($from . rawurlencode($image->name)),
                        $batch
                    ));

                    foreach ($batch as $image) {
                        $response = $responses[(string) $image->id] ?? null;

                        if ($response instanceof Response && $response->successful()
                            && str_starts_with((string) $response->header('Content-Type'), 'image/')) {
                            $disk->put($image->target, $response->body());
                            $copied++;
                        } else {
                            $missing[] = $image->name . ' (' . ($response instanceof Response ? 'HTTP ' . $response->status() : 'no response') . ')';
                        }
                    }

                    if (($i + 1) % 25 === 0) {
                        $this->line('  … ' . min(($i + 1) * self::PARALLEL, count($toDownload)) . '/' . count($toDownload) . ' downloaded');
                    }
                }

                foreach ($toRepath as $image) {
                    DB::table('images')->where('id', $image->id)->update(['path' => $image->target]);
                }
            }

            $this->table(['', 'Images'], [
                ['Old-system images', count($old)],
                ['File already there', count($old) - count($toDownload)],
                [$dryRun ? 'To download' : 'Downloaded', $dryRun ? count($toDownload) : $copied],
                [$dryRun ? 'Path to update (add ' . self::FOLDER . ')' : 'Paths updated', count($toRepath)],
                ['Not on the old server', $dryRun ? '-' : count($missing)],
            ]);

            foreach (array_slice($missing, 0, 20) as $line) {
                $this->warn('  ✗ ' . $line);
            }
            if (count($missing) > 20) {
                $this->warn('  … and ' . (count($missing) - 20) . ' more');
            }

            return self::SUCCESS;
        });
    }
}
