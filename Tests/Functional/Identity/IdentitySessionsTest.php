<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Functional\Identity;

use League\OAuth2\Client\Provider\GenericResourceOwner;
use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\EventListener\MarkSessionFreshListener;
use Mfc\OAuth2\Identity\IdentityManager;
use Mfc\OAuth2\Identity\IdentitySessions;
use Mfc\OAuth2\Identity\LoginIdentityTracker;
use Mfc\OAuth2\Identity\SessionFreshness;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Authentication\Event\AfterUserLoggedInEvent;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Session\SessionManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Which identity a session was created with, and ending the sessions of a removed identity
 */
final class IdentitySessionsTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['beuser'];

    protected array $testExtensionsToLoad = ['mfc/oauth2'];

    private function createUser(string $username, bool $admin = false): int
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('be_users');
        $connection->insert('be_users', ['username' => $username, 'admin' => (int)$admin, 'password' => 'not-a-valid-hash']);
        return (int)$connection->lastInsertId();
    }

    private function identity(int $beUser, string $identifier): int
    {
        $this->get(IdentityRepository::class)->insertForNewUser($beUser, 'keycloak', $identifier);
        return (int)$this->get(IdentityRepository::class)->findByIdentifier($identifier)['uid'];
    }

    /**
     * Creates a session record the way a login would have left it.
     *
     * @param array<string, mixed> $data
     */
    private function session(string $id, int $beUser, array $data): void
    {
        $backend = $this->get(SessionManager::class)->getSessionBackend('BE');
        $record = ['ses_userid' => $beUser, 'ses_iplock' => '[DISABLED]', 'ses_data' => serialize($data)];
        // the session of a user set up by the testing framework exists already
        $this->sessionExists($id) ? $backend->update($id, $record) : $backend->set($id, $record);
    }

    private function sessionExists(string $id): bool
    {
        try {
            $this->get(SessionManager::class)->getSessionBackend('BE')->get($id);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function login(BackendUserAuthentication $user): void
    {
        $this->get(MarkSessionFreshListener::class)(new AfterUserLoggedInEvent($user));
    }

    #[Test]
    public function loginWithAnIdentityIsRecordedInTheSession(): void
    {
        $uid = $this->createUser('alice');
        $identityUid = $this->identity($uid, 'keycloak|alice');
        $user = $this->setUpBackendUser($uid);
        $this->get(LoginIdentityTracker::class)->remember($uid, $identityUid);

        $this->login($user);

        self::assertSame($identityUid, $this->get(IdentitySessions::class)->identityOf($user));
        self::assertTrue($this->get(SessionFreshness::class)->isFresh($user));
    }

    #[Test]
    public function passwordLoginHasNoIdentity(): void
    {
        $uid = $this->createUser('alice');
        $this->identity($uid, 'keycloak|alice');
        $user = $this->setUpBackendUser($uid);

        $this->login($user);

        self::assertNull($this->get(IdentitySessions::class)->identityOf($user));
        self::assertTrue($this->get(SessionFreshness::class)->isFresh($user));
    }

    #[Test]
    public function identityOfAnotherUserIsNeverRecorded(): void
    {
        $alice = $this->createUser('alice');
        $bob = $this->createUser('bob');
        $aliceIdentity = $this->identity($alice, 'keycloak|alice');
        $bobUser = $this->setUpBackendUser($bob);
        // as if a value for alice had been left over when bob logs in
        $this->get(LoginIdentityTracker::class)->remember($bob, $aliceIdentity);

        $this->login($bobUser);

        self::assertNull($this->get(IdentitySessions::class)->identityOf($bobUser));
    }

    #[Test]
    public function identityIsOnlyHandedOverOnce(): void
    {
        $uid = $this->createUser('alice');
        $identityUid = $this->identity($uid, 'keycloak|alice');
        $user = $this->setUpBackendUser($uid);
        $this->get(LoginIdentityTracker::class)->remember($uid, $identityUid);
        $this->login($user);

        // the next login, with a password
        $this->login($user);

        self::assertNull($this->get(IdentitySessions::class)->identityOf($user));
    }

    #[Test]
    public function revokingEndsSessionsOfTheIdentityAndOfUnknownOrigin(): void
    {
        $uid = $this->createUser('alice');
        $removed = $this->identity($uid, 'keycloak|old');
        $other = $this->identity($uid, 'keycloak|new');
        $login = [SessionFreshness::SESSION_KEY => time()];
        $this->session('via-removed', $uid, $login + [IdentitySessions::SESSION_KEY => $removed]);
        $this->session('via-other', $uid, $login + [IdentitySessions::SESSION_KEY => $other]);
        $this->session('password', $uid, $login);
        // created before the extension recorded where a login came from
        $this->session('legacy', $uid, []);

        $count = $this->get(IdentitySessions::class)->revoke($uid, $removed);

        self::assertSame(2, $count);
        self::assertFalse($this->sessionExists('via-removed'));
        self::assertFalse($this->sessionExists('legacy'));
        self::assertTrue($this->sessionExists('via-other'));
        self::assertTrue($this->sessionExists('password'));
    }

    #[Test]
    public function revokingNeverTouchesSessionsOfOtherUsers(): void
    {
        $alice = $this->createUser('alice');
        $bob = $this->createUser('bob');
        $identity = $this->identity($alice, 'keycloak|alice');
        $this->session('bobs', $bob, [SessionFreshness::SESSION_KEY => time(), IdentitySessions::SESSION_KEY => $identity]);
        $this->session('bobs-legacy', $bob, []);

        $this->get(IdentitySessions::class)->revoke($alice, $identity);

        self::assertTrue($this->sessionExists('bobs'));
        self::assertTrue($this->sessionExists('bobs-legacy'));
    }

    #[Test]
    public function revokingKeepsTheNamedSession(): void
    {
        $uid = $this->createUser('alice');
        $identity = $this->identity($uid, 'keycloak|alice');
        $data = [SessionFreshness::SESSION_KEY => time(), IdentitySessions::SESSION_KEY => $identity];
        $this->session('current', $uid, $data);
        $this->session('elsewhere', $uid, $data);

        $this->get(IdentitySessions::class)->revoke($uid, $identity, 'current');

        self::assertTrue($this->sessionExists('current'));
        self::assertFalse($this->sessionExists('elsewhere'));
    }

    #[Test]
    public function unlinkingEndsTheSessionsOfTheIdentityButNotTheCurrentOne(): void
    {
        $uid = $this->createUser('alice');
        $user = $this->setUpBackendUser($uid);
        $manager = $this->get(IdentityManager::class);
        $manager->link($user, 'keycloak', 'keycloak|old', new GenericResourceOwner(['id' => 'old'], 'id'));
        $manager->link($user, 'keycloak', 'keycloak|new', new GenericResourceOwner(['id' => 'new'], 'id'));
        $old = (int)$this->get(IdentityRepository::class)->findByIdentifier('keycloak|old')['uid'];
        $new = (int)$this->get(IdentityRepository::class)->findByIdentifier('keycloak|new')['uid'];
        $login = [SessionFreshness::SESSION_KEY => time()];
        $this->session('attacker', $uid, $login + [IdentitySessions::SESSION_KEY => $old]);
        $this->session('new-login', $uid, $login + [IdentitySessions::SESSION_KEY => $new]);
        // the user unlinks the identity he is logged in with
        $currentId = $user->getSession()->getIdentifier();
        $this->session($currentId, $uid, $login + [IdentitySessions::SESSION_KEY => $old]);

        $manager->unlink($user, $old);

        self::assertFalse($this->sessionExists('attacker'));
        self::assertTrue($this->sessionExists('new-login'));
        self::assertTrue($this->sessionExists($currentId));
    }

    #[Test]
    public function adminDeletingAnIdentityEndsItsSessionsIncludingTheUsersOnly(): void
    {
        $victim = $this->createUser('victim');
        $identity = $this->identity($victim, 'keycloak|victim');
        $login = [SessionFreshness::SESSION_KEY => time()];
        $this->session('victims', $victim, $login + [IdentitySessions::SESSION_KEY => $identity]);
        $admin = $this->setUpBackendUser($this->createUser('root', true));
        $adminSession = $admin->getSession()->getIdentifier();
        $this->session($adminSession, (int)$admin->user['uid'], $login);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($admin);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['tx_oauth2_identities' => [$identity => ['delete' => 1]]], $admin);
        $dataHandler->process_cmdmap();

        self::assertFalse($this->sessionExists('victims'));
        self::assertTrue($this->sessionExists($adminSession));
        self::assertNull($this->get(IdentityRepository::class)->findByIdentifier('keycloak|victim'));
    }
}
