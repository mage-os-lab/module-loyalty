<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Model\Points;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;

/**
 * Tests which rate applies: that of the customer group when its row sets one, else that of the website.
 */
class RatesTest extends TestCase
{
    /**
     * A customer group row replaces the website rate; an empty cell, another group or no group keeps it.
     */
    public function testCustomerGroupRateFallsBackToTheWebsiteRate(): void
    {
        $rows = [
            '_1' => ['customer_group_id' => '2', 'points_per_unit' => '3', 'point_value' => ''],
            '_2' => ['customer_group_id' => '4', 'points_per_unit' => '0', 'point_value' => '0.05'],
        ];
        $points = $this->points(['points_per_unit' => '1', 'point_value' => '0.01', 'group_rates' => $rows]);

        $this->assertSame(
            [3.0, 0.01, 0.0, 0.05, 1.0, 0.01, 1.0],
            [
                $points->getPointsPerUnit(1, 2),
                $points->getPointValue(1, 2),
                $points->getPointsPerUnit(1, 4),
                $points->getPointValue(1, 4),
                $points->getPointsPerUnit(1, 1),
                $points->getPointValue(1, 1),
                $points->getPointsPerUnit(1),
            ]
        );
    }

    /**
     * Without rows by customer group, the website (or default) rates apply, and the caps read as no limit.
     */
    public function testWebsiteRatesWithoutGroupRows(): void
    {
        $points = $this->points(['points_per_unit' => '2', 'point_value' => '0.02']);

        $this->assertSame(
            [2.0, 0.02, 0, 0.0],
            [
                $points->getPointsPerUnit(1, 2),
                $points->getPointValue(1, 2),
                $points->getMaxPointsPerOrder(1),
                $points->getMaxShareOfSubtotal(1),
            ]
        );
    }

    /**
     * Points model reading the given settings of the store's website.
     *
     * @param array<string, mixed> $settings
     */
    private function points(array $settings): Points
    {
        $json = new Json();
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(function (string $path) use ($settings, $json) {
            $value = $settings[substr($path, strlen('mageos_loyalty/general/'))] ?? null;
            return is_array($value) ? $json->serialize($value) : $value;
        });
        return new Points($this->createStub(ResourceConnection::class), $config, $json);
    }
}
