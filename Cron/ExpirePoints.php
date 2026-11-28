<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Cron;

use DateTime;
use DateTimeZone;
use IntlDateFormatter;
use MageOS\Loyalty\Model\Points;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Stdlib\DateTime\DateTime as Clock;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Expires the points left of the gains older than the lifetime set in the admin, and first e-mails the customers
 * whose points will expire within the warning period, once per gain.
 *
 * With warnings, a gain never expires before its warning was sent nor before the date it announced: gains already
 * older than the lifetime when it is set, or when it is shortened, are warned about first.
 *
 * One run at a time: a second run would find nothing to expire (the ledger says what is left), but could e-mail
 * between the first run's mark and send.
 */
class ExpirePoints
{
    public const LIFETIME = 'mageos_loyalty/expiry/lifetime';
    public const WARNING = 'mageos_loyalty/expiry/warning_days';
    public const TEMPLATE = 'mageos_loyalty/expiry/email_template';
    public const IDENTITY = 'mageos_loyalty/expiry/email_identity';

    private const LOCK = 'mageos_loyalty_expire_points';
    private const DAY = 86400;

    /**
     * @param Points $points
     * @param ScopeConfigInterface $config
     * @param LockManagerInterface $lockManager
     * @param Clock $clock
     * @param CustomerRepositoryInterface $customerRepository
     * @param StoreManagerInterface $storeManager
     * @param TransportBuilder $transportBuilder
     * @param TimezoneInterface $timezone
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Points $points,
        private readonly ScopeConfigInterface $config,
        private readonly LockManagerInterface $lockManager,
        private readonly Clock $clock,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly TransportBuilder $transportBuilder,
        private readonly TimezoneInterface $timezone,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Warn, then expire; nothing when points never expire. One customer failing does not stop the others.
     */
    public function execute(): void
    {
        $lifetime = (int) $this->config->getValue(self::LIFETIME);
        if ($lifetime <= 0 || !$this->lockManager->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $now = $this->clock->gmtTimestamp();
            $expireCutoff = gmdate('Y-m-d H:i:s', $now - $lifetime * self::DAY);
            $warning = min($lifetime, max(0, (int) $this->config->getValue(self::WARNING)));
            $announcedBy = null;
            if ($warning > 0) {
                $announcedBy = gmdate('Y-m-d H:i:s', $now);
                $warnCutoff = gmdate('Y-m-d H:i:s', $now - ($lifetime - $warning) * self::DAY);
                // every gain warned now is past its lifetime by this date at the latest
                $expiresAt = $now + $warning * self::DAY;
                foreach ($this->points->getCustomersWithGainsBefore($warnCutoff, true) as $id) {
                    $this->safely($id, fn () => $this->takeAndWarn($id, $warnCutoff, $expiresAt));
                }
            }
            foreach ($this->points->getCustomersWithGainsBefore($expireCutoff, false, $announcedBy) as $id) {
                $this->safely($id, fn () => $this->points->expire($id, $expireCutoff, $announcedBy));
            }
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * Mark the customer's gains as warned and e-mail them; a failed e-mail removes the mark, to warn at the next run.
     *
     * @param int $customerId
     * @param string $warnCutoff UTC date
     * @param int $expiresAt UTC timestamp the warning announces
     */
    private function takeAndWarn(int $customerId, string $warnCutoff, int $expiresAt): void
    {
        $taken = $this->points->takeExpiryWarning($customerId, $warnCutoff, gmdate('Y-m-d H:i:s', $expiresAt));
        try {
            if ($taken['points'] > 0) {
                $this->warn($customerId, $taken['points'], $expiresAt);
            }
        } catch (Throwable $e) {
            // ponytail: a database failure here too leaves the gains marked without an e-mail;
            // sending under the customer's lock would close it, but hold orders during SMTP
            $this->points->releaseExpiryWarning($taken['ids']);
            throw $e;
        }
    }

    /**
     * E-mail the customer, in the language and time zone of their store view, that points will expire.
     *
     * @param int $customerId
     * @param int $points
     * @param int $expiresAt UTC timestamp of the first expiry
     */
    private function warn(int $customerId, int $points, int $expiresAt): void
    {
        $customer = $this->customerRepository->getById($customerId);
        $name = trim($customer->getFirstname() . ' ' . $customer->getLastname());
        $storeId = (int) $customer->getStoreId() ?: (int) $this->storeManager->getGroup(
            (string) $this->storeManager->getWebsite((int) $customer->getWebsiteId())->getDefaultGroupId()
        )->getDefaultStoreId();
        $date = $this->timezone->formatDateTime(
            new DateTime('@' . $expiresAt, new DateTimeZone('UTC')),
            IntlDateFormatter::LONG,
            IntlDateFormatter::NONE,
            (string) $this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId),
            $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, (string) $storeId)
        );
        $this->transportBuilder
            ->setTemplateIdentifier(
                (string) $this->config->getValue(self::TEMPLATE, ScopeInterface::SCOPE_STORE, $storeId)
            )
            ->setTemplateOptions(['area' => 'frontend', 'store' => $storeId])
            ->setTemplateVars([
                'customer_name' => $name,
                'points' => $points,
                'expires' => $date,
            ])
            ->setFromByScope(
                (string) $this->config->getValue(self::IDENTITY, ScopeInterface::SCOPE_STORE, $storeId),
                $storeId
            )
            ->addTo((string) $customer->getEmail(), $name)
            ->getTransport()
            ->sendMessage();
    }

    /**
     * Run one customer's step, logging a failure instead of stopping the run.
     *
     * @param int $customerId
     * @param callable $step
     */
    private function safely(int $customerId, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            $this->logger->error('Loyalty points expiry failed for customer ' . $customerId, ['exception' => $e]);
        }
    }
}
