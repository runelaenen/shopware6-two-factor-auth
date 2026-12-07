<?php

declare(strict_types=1);

namespace Tinect\TwoFactorAuth\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lets a customer skip the second factor on a browser that already passed it. The cookie only holds a random token,
 * its hash is stored with the customer, so customers and admins can see and revoke every trusted device.
 * Each device also remembers a fingerprint of the customer's password hash, so changing the password ends the trust
 * on every device.
 */
readonly class TrustedDeviceService
{
    public const COOKIE_NAME = 'tinect-2fa-trusted';
    public const TABLE = 'rl_2fa_trusted_device';

    private const USER_AGENT_LENGTH = 255;

    public function __construct(
        private Connection $connection,
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {
    }

    public function trust(Request $request, string $customerId, int $days): Cookie
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = new \DateTimeImmutable();
        $expiresAt = $now->modify(\sprintf('+%d days', $days));

        $this->connection->executeStatement(
            \sprintf('DELETE FROM `%s` WHERE `expires_at` < :now', self::TABLE),
            ['now' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT)]
        );

        // A browser holds one token, so a device trusted before on this browser is replaced, not listed twice.
        $this->connection->executeStatement(
            \sprintf('DELETE FROM `%s` WHERE `token_hash` = :tokenHash', self::TABLE),
            ['tokenHash' => self::hashToken($request->cookies->getString(self::COOKIE_NAME))]
        );

        $this->connection->insert(self::TABLE, [
            'id' => Uuid::randomBytes(),
            'customer_id' => Uuid::fromHexToBytes($customerId),
            'token_hash' => self::hashToken($token),
            'password_fingerprint' => $this->passwordFingerprint($customerId),
            'user_agent' => mb_substr((string) $request->headers->get('User-Agent'), 0, self::USER_AGENT_LENGTH),
            'expires_at' => $expiresAt->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'last_used_at' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'created_at' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $this->createCookie($token, $expiresAt->getTimestamp());
    }

    public function isTrusted(Request $request, string $customerId): bool
    {
        $token = $request->cookies->getString(self::COOKIE_NAME);
        if ($token === '' || !Uuid::isValid($customerId)) {
            return false;
        }

        $device = $this->connection->fetchAssociative(
            \sprintf(
                'SELECT `id`, `password_fingerprint` FROM `%s`
                WHERE `token_hash` = :tokenHash AND `customer_id` = :customerId AND `expires_at` > :now',
                self::TABLE
            ),
            [
                'tokenHash' => self::hashToken($token),
                'customerId' => Uuid::fromHexToBytes($customerId),
                'now' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ]
        );

        if ($device === false) {
            return false;
        }

        if (!hash_equals($this->passwordFingerprint($customerId), (string) $device['password_fingerprint'])) {
            $this->revokeAll($customerId);

            return false;
        }

        $this->connection->update(
            self::TABLE,
            ['last_used_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT)],
            ['id' => $device['id']]
        );

        return true;
    }

    /**
     * Devices that are still trusted, most recently used first. Devices trusted before the last password change are
     * removed on the way.
     *
     * @return list<array{id: string, userAgent: string, browser: string|null, os: string|null, current: bool, createdAt: string, lastUsedAt: string, expiresAt: string}>
     */
    public function getDevices(string $customerId, ?Request $request = null): array
    {
        if (!Uuid::isValid($customerId)) {
            return [];
        }

        /** @var list<array{id: string, token_hash: string, password_fingerprint: string, user_agent: string|null, created_at: string, last_used_at: string, expires_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT `id`, `token_hash`, `password_fingerprint`, `user_agent`, `created_at`, `last_used_at`, `expires_at`
                FROM `%s`
                WHERE `customer_id` = :customerId AND `expires_at` > :now
                ORDER BY `last_used_at` DESC',
                self::TABLE
            ),
            [
                'customerId' => Uuid::fromHexToBytes($customerId),
                'now' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ]
        );

        $fingerprint = $this->passwordFingerprint($customerId);
        $currentTokenHash = $request === null ? null : self::hashToken($request->cookies->getString(self::COOKIE_NAME));

        $devices = [];
        $stale = [];
        foreach ($rows as $row) {
            if (!hash_equals($fingerprint, $row['password_fingerprint'])) {
                $stale[] = $row['id'];

                continue;
            }

            $userAgent = (string) $row['user_agent'];
            $devices[] = [
                'id' => Uuid::fromBytesToHex($row['id']),
                'userAgent' => $userAgent,
                'browser' => self::detectBrowser($userAgent),
                'os' => self::detectOperatingSystem($userAgent),
                'current' => $currentTokenHash !== null && hash_equals($row['token_hash'], $currentTokenHash),
                'createdAt' => $row['created_at'],
                'lastUsedAt' => $row['last_used_at'],
                'expiresAt' => $row['expires_at'],
            ];
        }

        if ($stale !== []) {
            $this->connection->executeStatement(
                \sprintf('DELETE FROM `%s` WHERE `id` IN (:ids)', self::TABLE),
                ['ids' => $stale],
                ['ids' => ArrayParameterType::BINARY]
            );
        }

        return $devices;
    }

    public function countDevices(string $customerId): int
    {
        return \count($this->getDevices($customerId));
    }

    public function revoke(string $customerId, string $deviceId): void
    {
        if (!Uuid::isValid($customerId) || !Uuid::isValid($deviceId)) {
            return;
        }

        $this->connection->delete(self::TABLE, [
            'id' => Uuid::fromHexToBytes($deviceId),
            'customer_id' => Uuid::fromHexToBytes($customerId),
        ]);
    }

    public function revokeAll(string $customerId): void
    {
        if (!Uuid::isValid($customerId)) {
            return;
        }

        $this->connection->delete(self::TABLE, ['customer_id' => Uuid::fromHexToBytes($customerId)]);
    }

    public function isCurrentDevice(Request $request, string $deviceId): bool
    {
        $token = $request->cookies->getString(self::COOKIE_NAME);
        if ($token === '' || !Uuid::isValid($deviceId)) {
            return false;
        }

        return (bool) $this->connection->fetchOne(
            \sprintf('SELECT 1 FROM `%s` WHERE `id` = :id AND `token_hash` = :tokenHash', self::TABLE),
            ['id' => Uuid::fromHexToBytes($deviceId), 'tokenHash' => self::hashToken($token)]
        );
    }

    public function createClearCookie(): Cookie
    {
        return $this->createCookie('', 1);
    }

    private function createCookie(string $value, int $expiresAt): Cookie
    {
        return Cookie::create(
            name: self::COOKIE_NAME,
            value: $value,
            expire: $expiresAt,
            path: '/',
            secure: true,
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    private static function hashToken(string $token): string
    {
        return hash('sha256', $token, true);
    }

    private function passwordFingerprint(string $customerId): string
    {
        $passwordHash = (string) $this->connection->fetchOne(
            'SELECT `password` FROM `customer` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($customerId)]
        );

        return hash_hmac('sha256', 'tinect-2fa-trusted|' . $customerId . '|' . $passwordHash, $this->secret, true);
    }

    private static function detectBrowser(string $userAgent): ?string
    {
        // Order matters: most browsers also name the engines they are based on.
        $browsers = [
            'Edg/' => 'Edge',
            'EdgA/' => 'Edge',
            'EdgiOS/' => 'Edge',
            'OPR/' => 'Opera',
            'SamsungBrowser/' => 'Samsung Internet',
            'Vivaldi/' => 'Vivaldi',
            'Firefox/' => 'Firefox',
            'FxiOS/' => 'Firefox',
            'CriOS/' => 'Chrome',
            'Chrome/' => 'Chrome',
            'Safari/' => 'Safari',
        ];

        foreach ($browsers as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                return $name;
            }
        }

        return null;
    }

    private static function detectOperatingSystem(string $userAgent): ?string
    {
        $systems = [
            'iPad' => 'iPadOS',
            'iPhone' => 'iOS',
            'Android' => 'Android',
            'CrOS' => 'ChromeOS',
            'Windows' => 'Windows',
            'Macintosh' => 'macOS',
            'Linux' => 'Linux',
        ];

        foreach ($systems as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                return $name;
            }
        }

        return null;
    }
}
