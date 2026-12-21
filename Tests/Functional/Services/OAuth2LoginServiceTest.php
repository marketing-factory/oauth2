<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Functional\Services;

use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\Exceptions\NotRegisteredException;
use Mfc\OAuth2\Identity\LoginIdentityTracker;
use Mfc\OAuth2\ResourceServer\Registry;
use Mfc\OAuth2\Services\OAuth2LoginService;
use Mfc\OAuth2\Tests\Functional\Fixtures\StubbedKeycloak;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Runs the real login service and the real Keycloak resource server against a
 * real database. Only the two HTTP calls to the provider are stubbed.
 */
final class OAuth2LoginServiceTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['beuser'];

    protected array $testExtensionsToLoad = ['mfc/oauth2'];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'oauth2' => [
                'enableBackendLogin' => '1',
                'overrideUser' => '0',
                'linkExistingUsers' => '0',
                'backendUserRealNameFormat' => '%name%',
            ],
        ],
    ];

    /**
     * @param array<string, mixed> $extensionConfiguration
     */
    private function registerKeycloak(?callable $isAdmin = null, array $extensionConfiguration = [], bool $enabled = true): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2'] = array_merge(
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2'],
            $extensionConfiguration
        );
        Registry::addServer('keycloak', 'Login with Keycloak', StubbedKeycloak::class, [
            'enabled' => $enabled,
            'arguments' => [
                'authServerUrl' => 'https://sso.example.com',
                'realm' => 'example',
                'clientId' => 'typo3',
                'clientSecret' => 'secret',
                'groupMapping' => null,
                'isAdmin' => $isAdmin,
            ],
        ]);
    }

    /**
     * Mirrors one login request of the core authentication loop: getUser(), then authUser().
     *
     * @param array<string, mixed> $profile what the provider returns for the account that logs in
     * @return array{record: ?array, result: int}
     */
    private function login(array $profile): array
    {
        StubbedKeycloak::$profile = $profile;

        $serverParams = ['HTTP_HOST' => 'example.com', 'HTTPS' => 'on', 'SCRIPT_NAME' => '/index.php'];
        $request = (new ServerRequest('https://example.com/typo3/', 'GET', 'php://temp', [], $serverParams))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', new NormalizedParams($serverParams, [], '/var/www/html/public/index.php', '/var/www/html/public/'))
            ->withQueryParams([
                'resource-server-identifier' => 'keycloak',
                'state' => 'state',
                'code' => 'code',
                '__RequestToken' => 'token',
            ])
            ->withCookieParams(['typo3_oauth2_state' => 'state']);
        $GLOBALS['TYPO3_REQUEST'] = $request;

        // a new service instance per request, like the core creates one per authentication
        $service = new OAuth2LoginService(
            $this->get(ResponseFactoryInterface::class),
            $this->get(ExtensionConfiguration::class),
            $this->get(ConnectionPool::class),
            $this->get(EventDispatcherInterface::class),
            $this->get(PasswordHashFactory::class),
            $this->get(IdentityRepository::class),
            $this->get(LoginIdentityTracker::class)
        );
        $service->setLogger(new NullLogger());
        $service->initAuth(
            'getUserBE',
            ['status' => 'login'],
            ['db_user' => [
                'table' => 'be_users',
                'username_column' => 'username',
                'check_pid_clause' => '',
                'enable_clause' => '',
            ]],
            $this->createMock(BackendUserAuthentication::class)
        );

        $record = $service->getUser();
        return [
            'record' => $record,
            'result' => $record === null || $record === [] ? 100 : $service->authUser($record),
        ];
    }

    private function createBackendUser(string $username, string $email, bool $admin, string $oauthIdentifier = ''): int
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('be_users');
        $connection->insert('be_users', [
            'username' => $username,
            'email' => $email,
            'admin' => (int)$admin,
            'password' => 'not-a-valid-hash',
        ]);
        $uid = (int)$connection->lastInsertId();
        if ($oauthIdentifier !== '') {
            $this->get(IdentityRepository::class)->insertForNewUser($uid, explode('|', $oauthIdentifier)[0], $oauthIdentifier);
        }
        return $uid;
    }

    /**
     * @return list<string>
     */
    private function identifiersOf(int $uid): array
    {
        return array_column($this->get(IdentityRepository::class)->findByUser($uid), 'identifier');
    }

    private function fetchBackendUser(int $uid): array
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable('be_users')
            ->select(['*'], 'be_users', ['uid' => $uid])
            ->fetchAssociative();
    }

    private function countBackendUsers(): int
    {
        return (int)$this->get(ConnectionPool::class)->getConnectionForTable('be_users')
            ->count('*', 'be_users', []);
    }

    #[Test]
    public function userLinkedToHisOwnAccountCanLogIn(): void
    {
        $this->registerKeycloak();
        $uid = $this->createBackendUser('alice', 'alice@example.com', true, 'keycloak|alice-sub');

        $login = $this->login(['sub' => 'alice-sub', 'preferred_username' => 'alice', 'email' => 'alice@example.com']);

        self::assertSame(200, $login['result']);
        self::assertSame($uid, (int)$login['record']['uid']);
    }

    #[Test]
    public function linkedAdminCannotBeTakenOverByMatchingEmail(): void
    {
        $this->registerKeycloak();
        $uid = $this->createBackendUser('alice', 'alice@example.com', true, 'keycloak|alice-sub');

        $login = $this->login(['sub' => 'eve-sub', 'preferred_username' => 'eve', 'email' => 'alice@example.com']);

        self::assertSame(100, $login['result']);
        self::assertSame(['keycloak|alice-sub'], $this->identifiersOf($uid));
        self::assertSame(1, $this->countBackendUsers());
    }

    #[Test]
    public function unlinkedAdminCannotBeTakenOverByMatchingUsername(): void
    {
        $this->registerKeycloak();
        $uid = $this->createBackendUser('admin', 'admin@example.com', true);

        // the report needed two attempts: the first one stored the link, the second one logged in
        $first = $this->login(['sub' => 'eve-sub', 'preferred_username' => 'admin', 'email' => 'eve@example.com']);
        $second = $this->login(['sub' => 'eve-sub', 'preferred_username' => 'admin', 'email' => 'eve@example.com']);

        self::assertSame(100, $first['result']);
        self::assertSame(100, $second['result']);
        self::assertSame([], $this->identifiersOf($uid));
        self::assertSame(1, $this->countBackendUsers());
    }

    #[Test]
    public function unlinkedUserIsLinkedWhenLinkingIsEnabled(): void
    {
        $this->registerKeycloak(null, ['linkExistingUsers' => '1']);
        $uid = $this->createBackendUser('alice', 'alice@example.com', false);

        $login = $this->login(['sub' => 'alice-sub', 'preferred_username' => 'alice', 'email' => 'alice@example.com']);

        self::assertSame(200, $login['result']);
        self::assertSame($uid, (int)$login['record']['uid']);
        self::assertSame(['keycloak|alice-sub'], $this->identifiersOf($uid));
    }

    #[Test]
    public function linkedUserIsNeverRelinkedEvenWhenLinkingIsEnabled(): void
    {
        $this->registerKeycloak(null, ['linkExistingUsers' => '1']);
        $uid = $this->createBackendUser('alice', 'alice@example.com', true, 'keycloak|alice-sub');

        $login = $this->login(['sub' => 'eve-sub', 'preferred_username' => 'eve', 'email' => 'alice@example.com']);

        self::assertSame(100, $login['result']);
        self::assertSame(['keycloak|alice-sub'], $this->identifiersOf($uid));
    }

    #[Test]
    public function accountWithItsOwnUsernameAndEmailGetsItsOwnNonAdminUser(): void
    {
        $this->registerKeycloak(static fn(array $groups): bool => in_array('typo3-admins', $groups, true));
        $aliceUid = $this->createBackendUser('alice', 'alice@example.com', true, 'keycloak|alice-sub');

        $login = $this->login(['sub' => 'bob-sub', 'preferred_username' => 'bob', 'email' => 'bob@example.com']);

        self::assertSame(200, $login['result']);
        self::assertNotSame($aliceUid, (int)$login['record']['uid']);
        self::assertSame('bob', $login['record']['username']);
        self::assertSame(0, (int)$login['record']['admin']);
    }

    #[Test]
    public function emptyEmailDoesNotMatchUsersWithoutEmail(): void
    {
        $this->registerKeycloak(null, ['linkExistingUsers' => '1']);
        $uid = $this->createBackendUser('cli_user', '', true);

        $login = $this->login(['sub' => 'eve-sub', 'preferred_username' => 'eve', 'email' => '']);

        self::assertSame(200, $login['result']);
        self::assertNotSame($uid, (int)$login['record']['uid']);
        self::assertSame([], $this->identifiersOf($uid));
    }

    #[Test]
    public function keycloakUserIsNoAdminWithoutIsAdminCallable(): void
    {
        $this->registerKeycloak();

        $login = $this->login(['sub' => 'bob-sub', 'preferred_username' => 'bob', 'email' => 'bob@example.com', 'groups' => []]);

        self::assertSame(200, $login['result']);
        self::assertSame(0, (int)$login['record']['admin']);
    }

    #[Test]
    public function keycloakAdminStatusIsDecidedByIsAdminCallable(): void
    {
        $this->registerKeycloak(static fn(array $groups): bool => in_array('typo3-admins', $groups, true));

        $admin = $this->login(['sub' => 'a-sub', 'preferred_username' => 'a', 'email' => 'a@example.com', 'groups' => ['typo3-admins']]);
        $other = $this->login(['sub' => 'b-sub', 'preferred_username' => 'b', 'email' => 'b@example.com', 'groups' => []]);

        self::assertSame(1, (int)$admin['record']['admin']);
        self::assertSame(0, (int)$other['record']['admin']);
    }

    #[Test]
    public function disabledResourceServerIsHiddenAndCannotBeUsedToLogIn(): void
    {
        $this->registerKeycloak(null, [], false);
        $uid = $this->createBackendUser('alice', 'alice@example.com', true, 'keycloak|alice-sub');
        $before = $this->countBackendUsers();

        // a user that is already linked cannot log in ...
        $linked = $this->login(['sub' => 'alice-sub', 'preferred_username' => 'alice', 'email' => 'alice@example.com']);
        // ... and neither is a new user created
        $new = $this->login(['sub' => 'bob-sub', 'preferred_username' => 'bob', 'email' => 'bob@example.com']);

        self::assertSame([], Registry::getAvailableResourceServers());
        self::assertSame(100, $linked['result']);
        self::assertSame(100, $new['result']);
        self::assertSame($before, $this->countBackendUsers());
        self::assertSame($uid, (int)$this->fetchBackendUser($uid)['uid']);
    }

    #[Test]
    public function disabledResourceServerThrowsWhenRequestedFromRegistry(): void
    {
        $this->registerKeycloak(null, [], false);

        $this->expectException(NotRegisteredException::class);
        $this->expectExceptionCode(1795527060);
        Registry::getResourceServerInstance('keycloak');
    }

    #[Test]
    public function userWithSeveralIdentitiesCanLogInWithEachOfThem(): void
    {
        $this->registerKeycloak();
        $uid = $this->createBackendUser('alice', 'alice@example.com', false, 'keycloak|alice-old');
        $this->get(IdentityRepository::class)->insertForNewUser($uid, 'keycloak', 'keycloak|alice-new');

        $old = $this->login(['sub' => 'alice-old', 'preferred_username' => 'x', 'email' => 'x@example.com']);
        $new = $this->login(['sub' => 'alice-new', 'preferred_username' => 'y', 'email' => 'y@example.com']);

        self::assertSame(200, $old['result']);
        self::assertSame(200, $new['result']);
        self::assertSame($uid, (int)$old['record']['uid']);
        self::assertSame($uid, (int)$new['record']['uid']);
        self::assertSame(1, $this->countBackendUsers());
    }

    #[Test]
    public function successfulLoginIsRecordedOnTheIdentity(): void
    {
        $this->registerKeycloak();
        $uid = $this->createBackendUser('alice', 'alice@example.com', false, 'keycloak|alice-sub');

        $this->login(['sub' => 'alice-sub', 'preferred_username' => 'alice', 'email' => 'alice@example.com']);

        $identity = $this->get(IdentityRepository::class)->findByUser($uid)[0];
        self::assertGreaterThan(0, (int)$identity['last_login']);
    }

    #[Test]
    public function identifiersThatOnlyDifferInCaseAreDifferentIdentities(): void
    {
        $this->registerKeycloak();
        $uid = $this->createBackendUser('alice', 'alice@example.com', true, 'keycloak|Alice-Sub');

        $login = $this->login(['sub' => 'alice-sub', 'preferred_username' => 'mallory', 'email' => 'mallory@example.com']);

        // the other-cased subject is a new, non-admin user, never the admin
        self::assertSame(200, $login['result']);
        self::assertNotSame($uid, (int)$login['record']['uid']);
        self::assertSame(0, (int)$login['record']['admin']);
    }

    #[Test]
    public function newUserGetsItsIdentityStored(): void
    {
        $this->registerKeycloak();

        $login = $this->login(['sub' => 'bob-sub', 'preferred_username' => 'bob', 'email' => 'bob@example.com']);

        self::assertSame(['keycloak|bob-sub'], $this->identifiersOf((int)$login['record']['uid']));
    }

    #[Test]
    public function identityOfDeletedUserCannotLogIn(): void
    {
        $this->registerKeycloak();
        $uid = $this->createBackendUser('alice', 'alice@example.com', true, 'keycloak|alice-sub');
        $this->get(ConnectionPool::class)->getConnectionForTable('be_users')->update('be_users', ['deleted' => 1], ['uid' => $uid]);

        $login = $this->login(['sub' => 'alice-sub', 'preferred_username' => 'alice', 'email' => 'alice@example.com']);

        self::assertSame(100, $login['result']);
    }

    #[Test]
    public function userWithLinkedIdentityIsNotLinkedAgainByUsernameEvenWhenLinkingIsEnabled(): void
    {
        $this->registerKeycloak(null, ['linkExistingUsers' => '1']);
        $uid = $this->createBackendUser('alice', 'alice@example.com', true, 'keycloak|alice-sub');

        $login = $this->login(['sub' => 'eve-sub', 'preferred_username' => 'alice', 'email' => 'eve@example.com']);

        self::assertSame(100, $login['result']);
        self::assertSame(['keycloak|alice-sub'], $this->identifiersOf($uid));
    }
}
