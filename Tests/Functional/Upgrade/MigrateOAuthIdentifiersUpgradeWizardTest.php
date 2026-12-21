<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Functional\Upgrade;

use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\Upgrade\MigrateOAuthIdentifiersUpgradeWizard;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class MigrateOAuthIdentifiersUpgradeWizardTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['beuser'];

    protected array $testExtensionsToLoad = ['mfc/oauth2'];

    private function createUser(string $username, string $legacyIdentifier, bool $deleted = false): int
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('be_users');
        $connection->insert('be_users', [
            'username' => $username,
            'password' => 'not-a-valid-hash',
            'oauth_identifier' => $legacyIdentifier,
            'deleted' => (int)$deleted,
        ]);
        return (int)$connection->lastInsertId();
    }

    private function wizard(): MigrateOAuthIdentifiersUpgradeWizard
    {
        $wizard = new MigrateOAuthIdentifiersUpgradeWizard(
            $this->get(ConnectionPool::class),
            $this->get(IdentityRepository::class)
        );
        $wizard->setLogger(new NullLogger());
        return $wizard;
    }

    /**
     * @return array<string, int> identifier => be_user
     */
    private function identities(): array
    {
        $rows = $this->get(ConnectionPool::class)->getConnectionForTable('tx_oauth2_identities')
            ->select(['identifier', 'be_user'], 'tx_oauth2_identities')->fetchAllAssociative();
        return array_column($rows, 'be_user', 'identifier');
    }

    #[Test]
    public function existingIdentifiersAreMigrated(): void
    {
        $alice = $this->createUser('alice', 'keycloak|alice-sub');
        $bob = $this->createUser('bob', 'gitlab|42');
        $this->createUser('local', '');

        self::assertTrue($this->wizard()->updateNecessary());
        self::assertTrue($this->wizard()->executeUpdate());

        self::assertSame(['keycloak|alice-sub' => $alice, 'gitlab|42' => $bob], $this->identities());
        $row = $this->get(IdentityRepository::class)->findByIdentifier('gitlab|42');
        self::assertSame('gitlab', $row['provider']);
    }

    #[Test]
    public function migratedUsersCanBeFoundByTheirIdentity(): void
    {
        $alice = $this->createUser('alice', 'keycloak|alice-sub');

        $this->wizard()->executeUpdate();

        self::assertSame($alice, (int)$this->get(IdentityRepository::class)->findByIdentifier('keycloak|alice-sub')['be_user']);
        self::assertSame(1, $this->get(IdentityRepository::class)->countByUser($alice));
    }

    #[Test]
    public function migrationIsIdempotent(): void
    {
        $alice = $this->createUser('alice', 'keycloak|alice-sub');

        $this->wizard()->executeUpdate();
        self::assertFalse($this->wizard()->updateNecessary());
        $this->wizard()->executeUpdate();

        self::assertSame(['keycloak|alice-sub' => $alice], $this->identities());
    }

    #[Test]
    public function identitiesLinkedAfterwardsAreNotTouched(): void
    {
        $alice = $this->createUser('alice', 'keycloak|alice-old');
        $this->wizard()->executeUpdate();
        $this->get(IdentityRepository::class)->insertForNewUser($alice, 'keycloak', 'keycloak|alice-new');

        $this->wizard()->executeUpdate();

        self::assertSame(['keycloak|alice-old' => $alice, 'keycloak|alice-new' => $alice], $this->identities());
    }

    #[Test]
    public function oldColumnIsLeftUntouched(): void
    {
        $alice = $this->createUser('alice', 'keycloak|alice-sub');

        $this->wizard()->executeUpdate();

        $legacy = $this->get(ConnectionPool::class)->getConnectionForTable('be_users')
            ->select(['oauth_identifier'], 'be_users', ['uid' => $alice])->fetchOne();
        self::assertSame('keycloak|alice-sub', $legacy);
    }

    #[Test]
    public function deletedUsersAreNotMigrated(): void
    {
        $this->createUser('gone', 'keycloak|gone-sub', true);

        self::assertFalse($this->wizard()->updateNecessary());
        $this->wizard()->executeUpdate();

        self::assertSame([], $this->identities());
    }

    #[Test]
    public function duplicateIdentifierIsOnlyMigratedForTheOldestUser(): void
    {
        $first = $this->createUser('first', 'keycloak|shared');
        $this->createUser('second', 'keycloak|shared');

        $this->wizard()->executeUpdate();

        self::assertSame(['keycloak|shared' => $first], $this->identities());
    }

    #[Test]
    public function identifiersThatOnlyDifferInCaseStaySeparate(): void
    {
        $upper = $this->createUser('upper', 'keycloak|Sub');
        $lower = $this->createUser('lower', 'keycloak|sub');

        $this->wizard()->executeUpdate();

        self::assertSame(['keycloak|Sub' => $upper, 'keycloak|sub' => $lower], $this->identities());
    }
}
