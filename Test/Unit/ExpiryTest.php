<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Model\Points;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests which points expire: what is left of the gains once every debit consumed the oldest gains first (FIFO).
 */
class ExpiryTest extends TestCase
{
    private const CUTOFF = '2026-01-01 00:00:00';

    /**
     * Ledger entries (points, date) => points expiring at the cutoff.
     *
     * @return array<string, array{0: array<int, array{0: int, 1: string}>, 1: int}>
     */
    public static function cases(): array
    {
        $old = '2025-06-01 00:00:00';
        $older = '2025-03-01 00:00:00';
        $new = '2026-02-01 00:00:00';
        return [
            'old gain expires' => [[[100, $old]], 100],
            'recent gain does not expire' => [[[100, $new]], 0],
            'only what is left of a partly spent gain expires' => [[[100, $old], [-30, $old]], 70],
            'a spent gain does not expire' => [[[100, $old], [-100, $old]], 0],
            'a spend made after a recent gain still consumes the oldest one first' =>
                [[[100, $older], [100, $old], [100, $new], [-150, $new]], 50],
            'spends never exceed the gains: a recent gain is never touched by an old expiry' =>
                [[[100, $old], [100, $new], [-120, $new]], 0],
            'a negative balance is filled by the next gains, which do not expire twice' =>
                [[[100, $older], [-150, $older], [100, $old]], 50],
            'an adjustment taking points away consumes like a spend' => [[[100, $old], [-40, $new]], 60],
            'points given back on a cancellation are a new gain' => [[[100, $older], [-100, $old], [100, $old]], 100],
        ];
    }

    /**
     * Expiry counts only the points left of the gains older than the cutoff, oldest consumed first.
     *
     * @param array<int, array{0: int, 1: string}> $ledger
     * @param int $expected
     */
    #[DataProvider('cases')]
    public function testOnlyRemainingOldPointsExpire(array $ledger, int $expected): void
    {
        $this->assertSame($expected, $this->points()->expirable($this->entries($ledger), self::CUTOFF));
    }

    /**
     * Once the expiry is written in the ledger, the same points cannot expire again, even with new gains.
     *
     * @param array<int, array{0: int, 1: string}> $ledger
     * @param int $expired points the first run expires
     */
    #[DataProvider('cases')]
    public function testPointsNeverExpireTwice(array $ledger, int $expired): void
    {
        $points = $this->points();
        $entries = $this->entries($ledger);
        $entries[] = ['entry_id' => 100, 'points' => -$expired, 'created_at' => '2026-01-01 00:00:00'];
        $entries[] = ['entry_id' => 101, 'points' => 10, 'created_at' => '2026-01-01 00:00:01'];

        $this->assertSame(0, $points->expirable($entries, self::CUTOFF));
        $this->assertSame(
            array_sum(array_column($ledger, 0)) - $expired + 10,
            array_sum(array_column($points->lots($entries), 'left')),
            'What is left of the gains is the balance.'
        );
    }

    /**
     * The warning covers the points left of the gains entering the warning window and not warned yet, however
     * old they are; every gain of the window is marked, so the next run sends nothing for them.
     */
    public function testWarningCoversRemainingPointsOfGainsNotWarnedYet(): void
    {
        $entries = [
            $this->gain(1, 100, '2025-03-01 00:00:00'),
            $this->gain(2, 50, '2025-12-01 00:00:00', '2026-12-01 00:00:00'),
            $this->gain(3, 80, '2025-12-10 00:00:00'),
            $this->gain(4, 30, '2025-12-20 00:00:00'),
            $this->gain(5, 90, '2026-03-01 00:00:00'),
            $this->gain(6, -120, '2026-03-02 00:00:00'),
        ];

        $warning = $this->points()->warnable($entries, '2026-01-01 00:00:00');

        // the spend took gain 1 and 20 of gain 2: 30 left of 2 (already warned), 80 of 3, 30 of 4
        $this->assertSame(['points' => 110, 'ids' => [1, 3, 4]], $warning);

        foreach ($entries as &$entry) {
            if (in_array($entry['entry_id'], $warning['ids'], true)) {
                $entry['expiry_announced_at'] = '2026-12-28 00:00:00';
            }
        }
        $this->assertSame(['points' => 0, 'ids' => []], $this->points()->warnable($entries, '2026-01-01 00:00:00'));
    }

    /**
     * A gain already spent is marked without a warning: nothing of it can expire.
     */
    public function testNoWarningForSpentPoints(): void
    {
        $entries = [$this->gain(1, 100, '2025-12-01 00:00:00'), $this->gain(2, -100, '2025-12-02 00:00:00')];

        $this->assertSame(['points' => 0, 'ids' => [1]], $this->points()->warnable($entries, '2026-01-01 00:00:00'));
    }

    /**
     * First lifetime set on a store with points: gains older than the lifetime are warned about, not expired.
     */
    public function testWithWarningsOldGainsNeverWarnedDoNotExpire(): void
    {
        $entries = [$this->gain(1, 700, '2024-01-01 00:00:00')];

        $this->assertSame(0, $this->points()->expirable($entries, self::CUTOFF, '2026-11-28 00:00:00'));
        $this->assertSame(['points' => 700, 'ids' => [1]], $this->points()->warnable($entries, '2026-01-01 00:00:00'));
    }

    /**
     * Lifetime shortened after the warning: the points expire on the date the warning announced, not before.
     */
    public function testWithWarningsPointsExpireNotBeforeTheAnnouncedDate(): void
    {
        $entries = [$this->gain(1, 100, '2025-06-01 00:00:00', '2026-12-10 00:00:00')];

        $this->assertSame(0, $this->points()->expirable($entries, self::CUTOFF, '2026-12-09 23:59:59'));
        $this->assertSame(100, $this->points()->expirable($entries, self::CUTOFF, '2026-12-10 00:00:00'));
        $this->assertSame(100, $this->points()->expirable($entries, self::CUTOFF), 'Without warnings: as before.');
    }

    /**
     * An older gain announced later holds back the newer ones: what expires stays the oldest points left, so
     * the expiry entry consumes exactly them and nothing expires twice.
     */
    public function testWithWarningsOnlyTheOldestPointsExpire(): void
    {
        $entries = [
            $this->gain(1, 100, '2025-01-01 00:00:00', '2026-12-31 00:00:00'),
            $this->gain(2, 50, '2025-02-01 00:00:00', '2026-12-01 00:00:00'),
        ];

        $this->assertSame(0, $this->points()->expirable($entries, self::CUTOFF, '2026-12-05 00:00:00'));
        $this->assertSame(150, $this->points()->expirable($entries, self::CUTOFF, '2026-12-31 00:00:00'));
    }

    /**
     * Ledger row.
     *
     * @param int $id
     * @param int $points
     * @param string $date
     * @param string|null $announced expiry date the warning announced
     * @return array<string, int|string|null>
     */
    private function gain(int $id, int $points, string $date, ?string $announced = null): array
    {
        return ['entry_id' => $id, 'points' => $points, 'created_at' => $date, 'expiry_announced_at' => $announced];
    }

    /**
     * Ledger rows in the order they were written.
     *
     * @param array<int, array{0: int, 1: string}> $ledger
     * @return array<int, array<string, int|string|null>>
     */
    private function entries(array $ledger): array
    {
        $entries = [];
        foreach ($ledger as $i => [$points, $date]) {
            $entries[] = $this->gain($i + 1, $points, $date);
        }
        return $entries;
    }

    /**
     * Points model; these computations touch neither the database nor the configuration.
     */
    private function points(): Points
    {
        return new Points(
            $this->createStub(ResourceConnection::class),
            $this->createStub(ScopeConfigInterface::class),
            new Json()
        );
    }
}
