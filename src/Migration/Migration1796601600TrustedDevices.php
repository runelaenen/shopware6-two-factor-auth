<?php

declare(strict_types=1);

namespace Tinect\TwoFactorAuth\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Stores trusted devices, so customers and admins can see and revoke them. Cookies of the former stateless trust are
 * no longer accepted, those customers pass the second factor once more.
 */
class Migration1796601600TrustedDevices extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796601600;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `rl_2fa_trusted_device` (
                `id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NOT NULL,
                `token_hash` BINARY(32) NOT NULL,
                `password_fingerprint` BINARY(32) NOT NULL,
                `user_agent` VARCHAR(255) NULL,
                `expires_at` DATETIME(3) NOT NULL,
                `last_used_at` DATETIME(3) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.rl_2fa_trusted_device.token_hash` (`token_hash`),
                KEY `idx.rl_2fa_trusted_device.customer_id` (`customer_id`),
                KEY `idx.rl_2fa_trusted_device.expires_at` (`expires_at`),
                CONSTRAINT `fk.rl_2fa_trusted_device.customer_id` FOREIGN KEY (`customer_id`)
                    REFERENCES `customer` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }
}
