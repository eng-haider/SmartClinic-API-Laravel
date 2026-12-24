<?php

namespace Tests\Unit;

use App\Console\Commands\CopyOldQrCodes;
use PHPUnit\Framework\TestCase;

class CopyOldQrCodesMatchTest extends TestCase
{
    private function patient(int $id, string $name, ?string $phone, ?string $createdAt): object
    {
        return (object) ['id' => $id, 'name' => $name, 'phone' => $phone, 'created_at' => $createdAt];
    }

    /** Old id => new id, for one of the two rules. */
    private function ids(array $matches): array
    {
        return array_map(fn ($patient) => $patient->id, $matches);
    }

    private function oldPatients(): \Illuminate\Support\Collection
    {
        return collect([
            $this->patient(501, 'علي حسن', '07700000001', '2026-01-10 10:00:00'),
            $this->patient(502, 'زينب كاظم', '07700000002', '2026-02-10 11:00:00'),
            $this->patient(503, 'محمد جواد', '07700000003', '2026-03-10 12:00:00'),
            $this->patient(504, 'نور صباح', null, '2026-04-10 13:00:00'),
            // The same name and phone twice: only the time tells them apart
            $this->patient(505, 'حسين علي', '07700000005', '2026-05-10 14:00:00'),
            $this->patient(506, 'حسين علي', '07700000005', '2026-06-10 15:00:00'),
            $this->patient(507, 'سارة أحمد', '07700000007', '2026-07-10 16:00:00'),
        ]);
    }

    public function test_times_shifted_by_a_time_zone_still_match_everyone(): void
    {
        $new = collect([
            $this->patient(1, 'علي  حسن ', '0770-000-0001', '2026-01-10 13:00:00'),
            $this->patient(2, 'زينب كاظم', '07700000002', '2026-02-10 14:00:00'),
            $this->patient(3, 'محمد جواد', '07700000003', '2026-03-10 15:00:00'),
            $this->patient(4, 'نور صباح', null, '2026-04-10 16:00:00'),
            $this->patient(5, 'حسين علي', '07700000005', '2026-05-10 17:00:00'),
            $this->patient(6, 'حسين علي', '07700000005', '2026-06-10 18:00:00'),
            $this->patient(7, 'سارة أحمد عبد', '07700000007', '2026-07-10 19:00:00'), // renamed since
        ]);

        $result = CopyOldQrCodes::match($this->oldPatients(), $new);

        $this->assertSame([501 => 1, 502 => 2, 503 => 3, 504 => 4, 505 => 5, 506 => 6, 507 => 7], $this->ids($result['by_time']));
        $this->assertSame([], $result['by_name_phone']);
        $this->assertContains(3 * 3600, $result['shifts']);
    }

    public function test_without_the_old_times_only_a_unique_name_and_phone_match(): void
    {
        $new = $this->oldPatients()->values()->map(
            fn ($patient, $i) => $this->patient($i + 1, $patient->name, $patient->phone, '2026-12-01 09:00:0' . $i)
        );

        $result = CopyOldQrCodes::match($this->oldPatients(), $new);

        // Not 504 (no phone) nor 505 and 506 (cannot be told apart)
        $this->assertSame([], $result['by_time']);
        $this->assertSame([501 => 1, 502 => 2, 503 => 3, 507 => 7], $this->ids($result['by_name_phone']));
    }

    public function test_someone_else_is_never_matched(): void
    {
        $new = collect([
            $this->patient(1, 'مراجع آخر', '07800000001', '2026-01-10 10:00:00'), // same time only
            $this->patient(2, 'زينب كاظم', '07800000002', '2026-12-20 10:00:00'), // same name only
            $this->patient(3, 'شقيق محمد', '07700000003', '2026-12-20 11:00:00'), // same phone only
            $this->patient(4, 'نور صباح', null, null),
        ]);

        $result = CopyOldQrCodes::match($this->oldPatients(), $new);

        $this->assertSame([], $result['by_time']);
        $this->assertSame([], $result['by_name_phone']);
    }
}
