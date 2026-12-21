<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Domain;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Read access to the OAuth identities of backend users.
 *
 * Writes never happen here but through DataHandler (see IdentityManager) or,
 * for users the login service creates itself, through insertForNewUser().
 */
class IdentityRepository
{
    public const TABLE = 'tx_oauth2_identities';

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * Finds the identity row for exactly this identifier. The comparison is repeated in PHP,
     * so a database with a case-insensitive collation can never match "A" for "a".
     *
     * @return array<string, mixed>|null
     */
    public function findByIdentifier(string $identifier): ?array
    {
        if ($identifier === '') {
            return null;
        }
        $row = $this->connection()->select(['*'], self::TABLE, ['identifier' => $identifier])->fetchAssociative();
        if (!is_array($row) || !hash_equals((string)$row['identifier'], $identifier)) {
            return null;
        }
        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByUser(int $beUser): array
    {
        $queryBuilder = $this->connection()->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();
        return $queryBuilder
            ->select('*')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->eq('be_user', $queryBuilder->createNamedParameter($beUser, Connection::PARAM_INT)))
            ->orderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    public function countByUser(int $beUser): int
    {
        return $this->connection()->count('*', self::TABLE, ['be_user' => $beUser]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOneOfUser(int $beUser, int $identityUid): ?array
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $identityUid, 'be_user' => $beUser])->fetchAssociative();
        return is_array($row) ? $row : null;
    }

    public function touchLastLogin(int $identityUid): void
    {
        $this->connection()->update(self::TABLE, ['last_login' => time()], ['uid' => $identityUid]);
    }

    /**
     * Used by the login service for the user it creates itself (or links on explicit opt-in).
     * Throws on a duplicate identifier, the unique index is what prevents a race.
     */
    public function insertForNewUser(int $beUser, string $provider, string $identifier): void
    {
        $this->connection()->insert(self::TABLE, [
            'pid' => 0,
            'tstamp' => time(),
            'crdate' => time(),
            'be_user' => $beUser,
            'provider' => $provider,
            'identifier' => $identifier,
            'last_login' => 0,
        ]);
        $this->syncCounter($beUser);
    }

    /**
     * Keeps the inline counter on be_users in line with the real number of rows.
     */
    public function syncCounter(int $beUser): void
    {
        $this->connectionPool->getConnectionForTable('be_users')
            ->update('be_users', ['oauth_identities' => $this->countByUser($beUser)], ['uid' => $beUser]);
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}
