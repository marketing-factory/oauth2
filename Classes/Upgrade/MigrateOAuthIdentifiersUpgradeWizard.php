<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Upgrade;

use Mfc\OAuth2\Domain\IdentityRepository;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\DatabaseUpdatedPrerequisite;
use TYPO3\CMS\Install\Updates\UpgradeWizardInterface;

/**
 * Copies be_users.oauth_identifier (1:1) into tx_oauth2_identities (1:n).
 *
 * Idempotent and non-destructive: the old column is left untouched (rollback). Users that are
 * deleted are skipped. If several users carry the same identifier (which the old schema
 * did not prevent) only the oldest user keeps it and the others are reported, never guessed.
 */
#[UpgradeWizard('mfcOauth2MigrateIdentifiers')]
final class MigrateOAuthIdentifiersUpgradeWizard implements UpgradeWizardInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly IdentityRepository $repository,
    ) {}

    public function getTitle(): string
    {
        return 'Migrate OAuth2 identifiers of backend users to the new identities table';
    }

    public function getDescription(): string
    {
        return 'Copies be_users.oauth_identifier into tx_oauth2_identities so that a backend user can have several OAuth2 identities. '
            . 'The old column is kept. Users with a duplicate identifier are not migrated and reported.';
    }

    public function getPrerequisites(): array
    {
        return [DatabaseUpdatedPrerequisite::class];
    }

    public function updateNecessary(): bool
    {
        return $this->pendingRows() !== [];
    }

    public function executeUpdate(): bool
    {
        $seen = [];
        foreach ($this->pendingRows() as $row) {
            $identifier = (string)$row['oauth_identifier'];
            if (isset($seen[$identifier]) || $this->repository->findByIdentifier($identifier) !== null) {
                $this->logger?->warning('OAuth identifier is used by more than one backend user, not migrated', [
                    'be_user' => (int)$row['uid'],
                    'identifier' => $identifier,
                ]);
                continue;
            }
            $seen[$identifier] = true;
            $this->repository->insertForNewUser((int)$row['uid'], $this->providerOf($identifier), $identifier);
        }
        return true;
    }

    /**
     * Users that have an identifier but no identity row for it, oldest user first.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingRows(): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');
        $queryBuilder->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $queryBuilder
            ->select('uid', 'oauth_identifier')
            ->from('be_users')
            ->where($queryBuilder->expr()->neq('oauth_identifier', $queryBuilder->createNamedParameter('')))
            ->orderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();

        $pending = [];
        foreach ($rows as $row) {
            $identity = $this->repository->findByIdentifier((string)$row['oauth_identifier']);
            if ($identity === null || (int)$identity['be_user'] !== (int)$row['uid']) {
                $pending[] = $row;
            }
        }
        return $pending;
    }

    /**
     * Identifiers have always been "<provider>|<subject>"
     */
    private function providerOf(string $identifier): string
    {
        return substr(explode('|', $identifier, 2)[0], 0, 64);
    }
}
