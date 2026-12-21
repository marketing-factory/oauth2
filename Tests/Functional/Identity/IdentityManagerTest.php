<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Functional\Identity;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use Mfc\OAuth2\DataHandler\IdentityGuard;
use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\Event\IdentityLinking;
use Mfc\OAuth2\Identity\IdentityException;
use Mfc\OAuth2\Identity\IdentityManager;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Link and unlink rules, and the DataHandler guard that keeps identities
 * from being created or moved by anything but a proven OAuth round trip.
 */
final class IdentityManagerTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['beuser'];

    protected array $testExtensionsToLoad = ['mfc/oauth2'];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'oauth2' => [
                'maxIdentitiesPerUser' => '3',
            ],
        ],
    ];

    private function createUser(string $username, bool $admin = false): int
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('be_users');
        $connection->insert('be_users', [
            'username' => $username,
            'admin' => (int)$admin,
            'password' => 'not-a-valid-hash',
        ]);
        return (int)$connection->lastInsertId();
    }

    private function actingAs(int $uid): BackendUserAuthentication
    {
        return $this->setUpBackendUser($uid);
    }

    private function repository(): IdentityRepository
    {
        return $this->get(IdentityRepository::class);
    }

    private function manager(): IdentityManager
    {
        return $this->get(IdentityManager::class);
    }

    private function link(BackendUserAuthentication $user, string $identifier, ?IdentityManager $manager = null): void
    {
        ($manager ?? $this->manager())->link($user, 'keycloak', $identifier, new GenericResourceOwner(['id' => $identifier], 'id'));
    }

    private function expectRefusal(string $reason): void
    {
        $this->expectException(IdentityException::class);
        $this->expectExceptionMessage($reason);
    }

    /**
     * @return list<string>
     */
    private function identifiersOf(int $uid): array
    {
        return array_column($this->repository()->findByUser($uid), 'identifier');
    }

    #[Test]
    public function nonAdminUserCanLinkAnIdentityToHimself(): void
    {
        $uid = $this->createUser('alice');

        $this->link($this->actingAs($uid), 'keycloak|alice-1');

        self::assertSame(['keycloak|alice-1'], $this->identifiersOf($uid));
        $row = $this->repository()->findByIdentifier('keycloak|alice-1');
        self::assertSame('keycloak', $row['provider']);
        self::assertSame(1, (int)$this->get(ConnectionPool::class)->getConnectionForTable('be_users')->select(['oauth_identities'], 'be_users', ['uid' => $uid])->fetchOne());
    }

    #[Test]
    public function userCanHaveSeveralIdentities(): void
    {
        $uid = $this->createUser('alice');
        $user = $this->actingAs($uid);

        $this->link($user, 'keycloak|old');
        $this->link($user, 'keycloak|new');

        self::assertSame(['keycloak|old', 'keycloak|new'], $this->identifiersOf($uid));
    }

    #[Test]
    public function identityOfAnotherUserIsNeverMoved(): void
    {
        $owner = $this->createUser('owner');
        $thief = $this->createUser('thief');
        $this->link($this->actingAs($owner), 'keycloak|shared');

        try {
            $this->link($this->actingAs($thief), 'keycloak|shared');
            self::fail('Linking an identity owned by another user must fail');
        } catch (IdentityException $exception) {
            self::assertSame(IdentityException::OWNED_BY_OTHER, $exception->reason);
        }

        self::assertSame(['keycloak|shared'], $this->identifiersOf($owner));
        self::assertSame([], $this->identifiersOf($thief));
    }

    #[Test]
    public function linkingTheSameIdentityTwiceIsRefused(): void
    {
        $user = $this->actingAs($this->createUser('alice'));
        $this->link($user, 'keycloak|alice-1');

        $this->expectRefusal(IdentityException::ALREADY_LINKED);
        $this->link($user, 'keycloak|alice-1');
    }

    #[Test]
    public function identityLimitIsEnforced(): void
    {
        $uid = $this->createUser('alice');
        $user = $this->actingAs($uid);
        foreach (['a', 'b', 'c'] as $suffix) {
            $this->link($user, 'keycloak|' . $suffix);
        }

        try {
            $this->link($user, 'keycloak|d');
            self::fail('The limit of 3 identities must be enforced');
        } catch (IdentityException $exception) {
            self::assertSame(IdentityException::LIMIT_REACHED, $exception->reason);
        }
        self::assertCount(3, $this->identifiersOf($uid));
    }

    #[Test]
    public function listenerCanVetoLinking(): void
    {
        $uid = $this->createUser('alice');
        $dispatcher = new class () implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof IdentityLinking) {
                    $event->deny();
                }
                return $event;
            }
        };
        $manager = new IdentityManager(
            $this->repository(),
            $dispatcher,
            $this->get(ExtensionConfiguration::class)
        );

        try {
            $this->link($this->actingAs($uid), 'keycloak|alice-1', $manager);
            self::fail('A vetoed link must fail');
        } catch (IdentityException $exception) {
            self::assertSame(IdentityException::DENIED, $exception->reason);
        }
        self::assertSame([], $this->identifiersOf($uid));
    }

    #[Test]
    public function identityCanBeUnlinkedWhileAnotherRemains(): void
    {
        $uid = $this->createUser('alice');
        $user = $this->actingAs($uid);
        $this->link($user, 'keycloak|old');
        $this->link($user, 'keycloak|new');
        $old = $this->repository()->findByIdentifier('keycloak|old');

        $this->manager()->unlink($user, (int)$old['uid']);

        self::assertSame(['keycloak|new'], $this->identifiersOf($uid));
        self::assertNull($this->repository()->findByIdentifier('keycloak|old'));
        // freed identifier can be linked again, also by somebody else
        $this->link($this->actingAs($this->createUser('bob')), 'keycloak|old');
    }

    #[Test]
    public function lastIdentityCannotBeUnlinked(): void
    {
        $uid = $this->createUser('alice');
        $user = $this->actingAs($uid);
        $this->link($user, 'keycloak|only');
        $only = $this->repository()->findByIdentifier('keycloak|only');

        try {
            $this->manager()->unlink($user, (int)$only['uid']);
            self::fail('The last identity must not be unlinkable');
        } catch (IdentityException $exception) {
            self::assertSame(IdentityException::LAST_IDENTITY, $exception->reason);
        }
        self::assertSame(['keycloak|only'], $this->identifiersOf($uid));
    }

    #[Test]
    public function identityOfAnotherUserCannotBeUnlinked(): void
    {
        $victim = $this->createUser('victim');
        $victimUser = $this->actingAs($victim);
        $this->link($victimUser, 'keycloak|v1');
        $this->link($victimUser, 'keycloak|v2');
        $target = $this->repository()->findByIdentifier('keycloak|v1');
        $attacker = $this->actingAs($this->createUser('attacker'));
        $this->link($attacker, 'keycloak|a1');
        $this->link($attacker, 'keycloak|a2');

        try {
            $this->manager()->unlink($attacker, (int)$target['uid']);
            self::fail('Unlinking a foreign identity must fail');
        } catch (IdentityException $exception) {
            self::assertSame(IdentityException::NOT_FOUND, $exception->reason);
        }
        self::assertSame(['keycloak|v1', 'keycloak|v2'], $this->identifiersOf($victim));
    }

    #[Test]
    public function databaseRefusesTheSameIdentifierTwice(): void
    {
        $first = $this->createUser('alice');
        $second = $this->createUser('bob');
        $this->repository()->insertForNewUser($first, 'keycloak', 'keycloak|x');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->repository()->insertForNewUser($second, 'keycloak', 'keycloak|x');
    }

    #[Test]
    public function adminCannotCreateIdentitiesThroughDataHandler(): void
    {
        $victim = $this->createUser('victim');
        $admin = $this->actingAs($this->createUser('root', true));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([
            'tx_oauth2_identities' => ['NEW1' => ['pid' => 0, 'be_user' => $victim, 'provider' => 'keycloak', 'identifier' => 'keycloak|attacker']],
        ], [], $admin);
        $dataHandler->process_datamap();

        self::assertNull($this->repository()->findByIdentifier('keycloak|attacker'));
        self::assertSame([], $this->identifiersOf($victim));
    }

    #[Test]
    public function adminCannotRewriteAnIdentityThroughDataHandler(): void
    {
        $victim = $this->createUser('victim');
        $this->repository()->insertForNewUser($victim, 'keycloak', 'keycloak|victim');
        $row = $this->repository()->findByIdentifier('keycloak|victim');
        $admin = $this->actingAs($this->createUser('root', true));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([
            'tx_oauth2_identities' => [$row['uid'] => ['identifier' => 'keycloak|attacker']],
        ], [], $admin);
        $dataHandler->process_datamap();

        self::assertNotNull($this->repository()->findByIdentifier('keycloak|victim'));
        self::assertNull($this->repository()->findByIdentifier('keycloak|attacker'));
    }

    #[Test]
    public function adminCannotMoveAnIdentityToAnotherUserThroughDataHandler(): void
    {
        $victim = $this->createUser('victim');
        $other = $this->createUser('other');
        $this->repository()->insertForNewUser($victim, 'keycloak', 'keycloak|victim');
        $row = $this->repository()->findByIdentifier('keycloak|victim');
        $admin = $this->actingAs($this->createUser('root', true));

        // once through the identity, once through the inline field of the user
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([
            'tx_oauth2_identities' => [$row['uid'] => ['be_user' => $other]],
            'be_users' => [$other => ['oauth_identities' => (string)$row['uid']]],
        ], [], $admin);
        $dataHandler->process_datamap();

        self::assertSame(['keycloak|victim'], $this->identifiersOf($victim));
        self::assertSame([], $this->identifiersOf($other));
    }

    #[Test]
    public function adminCannotCopyOrMoveAnIdentityThroughDataHandler(): void
    {
        $victim = $this->createUser('victim');
        $this->repository()->insertForNewUser($victim, 'keycloak', 'keycloak|victim');
        $row = $this->repository()->findByIdentifier('keycloak|victim');
        $admin = $this->actingAs($this->createUser('root', true));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['tx_oauth2_identities' => [$row['uid'] => ['copy' => 0, 'move' => 0]]], $admin);
        $dataHandler->process_cmdmap();

        self::assertSame(['keycloak|victim'], $this->identifiersOf($victim));
        self::assertCount(1, $this->get(ConnectionPool::class)->getConnectionForTable('tx_oauth2_identities')->select(['uid'], 'tx_oauth2_identities')->fetchAllAssociative());
    }

    #[Test]
    public function adminCanDeleteAnIdentityThroughDataHandler(): void
    {
        $victim = $this->createUser('victim');
        $this->repository()->insertForNewUser($victim, 'keycloak', 'keycloak|victim');
        $row = $this->repository()->findByIdentifier('keycloak|victim');
        $admin = $this->actingAs($this->createUser('root', true));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['tx_oauth2_identities' => [$row['uid'] => ['delete' => 1]]], $admin);
        $dataHandler->process_cmdmap();

        self::assertNull($this->repository()->findByIdentifier('keycloak|victim'));
    }

    #[Test]
    public function onlyTheAuthorizedDataHandlerInstanceMayWriteIdentities(): void
    {
        // an admin, so only the guard (not adminOnly) stands in the way
        $uid = $this->createUser('alice', true);
        $user = $this->actingAs($uid);
        // authorizing is only possible for code, a plain DataHandler instance is not authorized
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([
            'tx_oauth2_identities' => ['NEW1' => ['pid' => 0, 'be_user' => $uid, 'provider' => 'keycloak', 'identifier' => 'keycloak|self-made']],
        ], [], $user);
        $dataHandler->process_datamap();

        self::assertNull($this->repository()->findByIdentifier('keycloak|self-made'));
        // and authorizing one instance does not authorize another
        $other = GeneralUtility::makeInstance(DataHandler::class);
        IdentityGuard::authorize(GeneralUtility::makeInstance(DataHandler::class));
        $other->start([
            'tx_oauth2_identities' => ['NEW1' => ['pid' => 0, 'be_user' => $uid, 'provider' => 'keycloak', 'identifier' => 'keycloak|self-made']],
        ], [], $user);
        $other->process_datamap();
        self::assertNull($this->repository()->findByIdentifier('keycloak|self-made'));
    }

    #[Test]
    public function copyingAUserNeverDuplicatesOrStealsItsIdentities(): void
    {
        $victim = $this->createUser('victim');
        $this->repository()->insertForNewUser($victim, 'keycloak', 'keycloak|victim');
        $this->get(ConnectionPool::class)->getConnectionForTable('be_users')->update('be_users', ['oauth_identities' => 1], ['uid' => $victim]);
        $admin = $this->actingAs($this->createUser('root', true));
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($admin);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['be_users' => [$victim => ['copy' => 0]]], $admin);
        try {
            $dataHandler->process_cmdmap();
        } catch (\Throwable) {
            // a refused copy is fine, a copy that carries over the identity is not
        }

        self::assertSame(['keycloak|victim'], $this->identifiersOf($victim));
        $rows = $this->get(ConnectionPool::class)->getConnectionForTable('tx_oauth2_identities')->select(['uid'], 'tx_oauth2_identities')->fetchAllAssociative();
        self::assertCount(1, $rows);
    }
}
