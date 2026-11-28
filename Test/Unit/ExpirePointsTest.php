<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Cron\ExpirePoints;
use MageOS\Loyalty\Model\Points;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the expiry cron: when it runs, the dates it expires and warns at, and that one failure stops nothing.
 */
class ExpirePointsTest extends TestCase
{
    /**
     * Calls made to the points ledger, as "method arguments".
     *
     * @var string[]
     */
    private array $calls = [];

    /**
     * With no lifetime set, points never expire and nobody is warned.
     */
    public function testNothingHappensWithoutLifetime(): void
    {
        $this->cron(0, 30)->execute();

        $this->assertSame([], $this->calls);
    }

    /**
     * Gains entering the warning period are warned about, with the date the warning announces; gains older
     * than the lifetime expire once that date is past. A warning that fails is released, to be sent again at the
     * next run, and does not stop the expiry.
     */
    public function testExpiresAtLifetimeAndWarnsWithinTheWarningPeriod(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $errors = 0;
        $logger->method('error')->willReturnCallback(function () use (&$errors): void {
            $errors++;
        });

        $this->cron(365, 30, $logger)->execute();

        $this->assertSame([
            'customers 2025-12-28 00:00:00 unwarned',
            'warn 7 2025-12-28 00:00:00 2026-12-28 00:00:00',
            'release 1',
            'customers 2025-11-28 00:00:00 announced by 2026-11-28 00:00:00',
            'expire 7 2025-11-28 00:00:00 2026-11-28 00:00:00',
        ], $this->calls);
        $this->assertSame(1, $errors, 'The e-mail of the unknown customer failed and was logged.');
    }

    /**
     * Without warnings, gains older than the lifetime expire, whatever a former warning announced.
     */
    public function testWithoutWarningsExpiresAtLifetime(): void
    {
        $this->cron(365, 0)->execute();

        $this->assertSame(['customers 2025-11-28 00:00:00', 'expire 7 2025-11-28 00:00:00'], $this->calls);
    }

    /**
     * Cron for a lifetime and a warning period in days, on 2026-11-28 at midnight UTC; customer 7 has points.
     *
     * @param int $lifetime
     * @param int $warning
     * @param LoggerInterface|null $logger
     */
    private function cron(int $lifetime, int $warning, ?LoggerInterface $logger = null): ExpirePoints
    {
        $points = $this->createStub(Points::class);
        $points->method('getCustomersWithGainsBefore')->willReturnCallback(
            function (string $cutoff, bool $unwarned = false, ?string $announcedBy = null): array {
                $this->calls[] = 'customers ' . $cutoff . ($unwarned ? ' unwarned' : '')
                    . ($announcedBy ? ' announced by ' . $announcedBy : '');
                return [7];
            }
        );
        $points->method('takeExpiryWarning')->willReturnCallback(
            function (int $id, string $warn, string $expiresAt): array {
                $this->calls[] = "warn $id $warn $expiresAt";
                return ['points' => 40, 'ids' => [1]];
            }
        );
        $points->method('releaseExpiryWarning')->willReturnCallback(function (array $ids): void {
            $this->calls[] = 'release ' . implode(',', $ids);
        });
        $points->method('expire')->willReturnCallback(
            function (int $id, string $cutoff, ?string $announcedBy = null): int {
                $this->calls[] = trim("expire $id $cutoff $announcedBy");
                return 10;
            }
        );
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            [ExpirePoints::LIFETIME, 'default', null, (string) $lifetime],
            [ExpirePoints::WARNING, 'default', null, (string) $warning],
        ]);
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(gmmktime(0, 0, 0, 11, 28, 2026));
        $customers = $this->createStub(CustomerRepositoryInterface::class);
        $customers->method('getById')->willThrowException(new NoSuchEntityException());

        return new ExpirePoints(
            $points,
            $config,
            $lock,
            $clock,
            $customers,
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(TransportBuilder::class),
            $this->createStub(TimezoneInterface::class),
            $logger ?? $this->createStub(LoggerInterface::class)
        );
    }
}
