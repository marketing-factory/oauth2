<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Functional\Identity;

use Mfc\OAuth2\Identity\IdentityException;
use Mfc\OAuth2\Identity\LinkFlow;
use Mfc\OAuth2\Identity\SessionFreshness;
use Mfc\OAuth2\ResourceServer\Registry;
use Mfc\OAuth2\Tests\Functional\Fixtures\StubbedKeycloak;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The OAuth round trip that proves control over an account. The two HTTP calls to the provider are stubbed.
 */
final class LinkFlowTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['beuser'];

    protected array $testExtensionsToLoad = ['mfc/oauth2'];

    protected function setUp(): void
    {
        parent::setUp();
        Registry::reset();
        Registry::addServer('keycloak', 'Keycloak', StubbedKeycloak::class, [
            'enabled' => true,
            'arguments' => [
                'authServerUrl' => 'https://sso.example.com',
                'realm' => 'example',
                'clientId' => 'typo3',
                'clientSecret' => 'secret',
                'groupMapping' => null,
            ],
        ]);
        StubbedKeycloak::$profile = ['sub' => 'alice-sub', 'preferred_username' => 'alice', 'email' => 'alice@example.com'];
        $serverParams = ['HTTP_HOST' => 'example.com', 'HTTPS' => 'on', 'SCRIPT_NAME' => '/index.php'];
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest('https://example.com/typo3/', 'GET', 'php://temp', [], $serverParams))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', new NormalizedParams($serverParams, [], '/var/www/html/public/index.php', '/var/www/html/public/'));
    }

    private function flow(): LinkFlow
    {
        $flow = $this->get(LinkFlow::class);
        $flow->setLogger(new NullLogger());
        return $flow;
    }

    private function createUser(string $username): BackendUserAuthentication
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('be_users');
        $connection->insert('be_users', ['username' => $username, 'password' => 'not-a-valid-hash']);
        $user = $this->setUpBackendUser((int)$connection->lastInsertId());
        $this->get(SessionFreshness::class)->markLogin($user);
        return $user;
    }

    private function callbackRequest(array $query): ServerRequestInterface
    {
        return $GLOBALS['TYPO3_REQUEST']->withQueryParams($query);
    }

    /**
     * @return string the state the "provider" has to hand back
     */
    private function begin(BackendUserAuthentication $user): string
    {
        $url = $this->flow()->begin($user, 'keycloak');
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        return (string)$query['state'];
    }

    private function expectRefusal(string $reason): void
    {
        $this->expectException(IdentityException::class);
        $this->expectExceptionMessage($reason);
    }

    #[Test]
    public function authorizationUrlPointsToTheLinkCallbackAndNotToTheLogin(): void
    {
        $user = $this->createUser('alice');

        $url = $this->flow()->begin($user, 'keycloak');
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

        self::assertStringContainsString('/oauth2/identity/callback', $query['redirect_uri']);
        self::assertStringNotContainsString('login', $query['redirect_uri']);
        self::assertNotSame('', $query['state']);
    }

    #[Test]
    public function matchingCallbackYieldsTheResourceOwner(): void
    {
        $user = $this->createUser('alice');
        $state = $this->begin($user);

        $result = $this->flow()->complete($user, $this->callbackRequest(['state' => $state, 'code' => 'code']));

        self::assertSame('keycloak', $result['provider']);
        self::assertSame('keycloak|alice-sub', $result['server']->getOAuthIdentifier($result['owner']));
    }

    #[Test]
    public function callbackWithAnotherStateIsRefused(): void
    {
        $user = $this->createUser('alice');
        $this->begin($user);

        $this->expectRefusal(IdentityException::FLOW_INVALID);
        $this->flow()->complete($user, $this->callbackRequest(['state' => 'attackers-state', 'code' => 'code']));
    }

    #[Test]
    public function callbackWithoutPendingLinkIsRefused(): void
    {
        $user = $this->createUser('alice');

        $this->expectRefusal(IdentityException::FLOW_INVALID);
        $this->flow()->complete($user, $this->callbackRequest(['state' => 'anything', 'code' => 'code']));
    }

    #[Test]
    public function callbackWithEmptyStateIsRefused(): void
    {
        $user = $this->createUser('alice');
        $this->begin($user);

        $this->expectRefusal(IdentityException::FLOW_INVALID);
        $this->flow()->complete($user, $this->callbackRequest(['state' => '', 'code' => 'code']));
    }

    #[Test]
    public function stateCanOnlyBeUsedOnce(): void
    {
        $user = $this->createUser('alice');
        $state = $this->begin($user);
        $this->flow()->complete($user, $this->callbackRequest(['state' => $state, 'code' => 'code']));

        $this->expectRefusal(IdentityException::FLOW_INVALID);
        $this->flow()->complete($user, $this->callbackRequest(['state' => $state, 'code' => 'code']));
    }

    #[Test]
    public function failedCallbackConsumesTheState(): void
    {
        $user = $this->createUser('alice');
        $state = $this->begin($user);
        try {
            $this->flow()->complete($user, $this->callbackRequest(['state' => 'wrong', 'code' => 'code']));
            self::fail('The wrong state must be refused');
        } catch (IdentityException) {
        }

        $this->expectRefusal(IdentityException::FLOW_INVALID);
        $this->flow()->complete($user, $this->callbackRequest(['state' => $state, 'code' => 'code']));
    }

    #[Test]
    public function expiredStateIsRefused(): void
    {
        $user = $this->createUser('alice');
        $state = $this->begin($user);
        $pending = $user->getSessionData(LinkFlow::SESSION_KEY);
        $pending['expires'] = time() - 1;
        $user->setAndSaveSessionData(LinkFlow::SESSION_KEY, $pending);

        $this->expectRefusal(IdentityException::FLOW_INVALID);
        $this->flow()->complete($user, $this->callbackRequest(['state' => $state, 'code' => 'code']));
    }

    #[Test]
    public function stateStartedByAnotherUserIsRefused(): void
    {
        $alice = $this->createUser('alice');
        $state = $this->begin($alice);
        $pending = $alice->getSessionData(LinkFlow::SESSION_KEY);
        $mallory = $this->createUser('mallory');
        // as if the pending link had been smuggled into mallory's session
        $mallory->setAndSaveSessionData(LinkFlow::SESSION_KEY, $pending);

        $this->expectRefusal(IdentityException::FLOW_INVALID);
        $this->flow()->complete($mallory, $this->callbackRequest(['state' => $state, 'code' => 'code']));
    }

    #[Test]
    public function linkCannotBeStartedFromAStaleSession(): void
    {
        $user = $this->createUser('alice');
        $user->setAndSaveSessionData(SessionFreshness::SESSION_KEY, time() - 100000);

        $this->expectRefusal(IdentityException::SESSION_NOT_FRESH);
        $this->flow()->begin($user, 'keycloak');
    }

    #[Test]
    public function linkCannotBeCompletedAfterTheSessionWentStale(): void
    {
        $user = $this->createUser('alice');
        $state = $this->begin($user);
        $user->setAndSaveSessionData(SessionFreshness::SESSION_KEY, time() - 100000);

        $this->expectRefusal(IdentityException::SESSION_NOT_FRESH);
        $this->flow()->complete($user, $this->callbackRequest(['state' => $state, 'code' => 'code']));
    }

    #[Test]
    public function providerErrorIsRefused(): void
    {
        $user = $this->createUser('alice');
        $state = $this->begin($user);

        $this->expectRefusal(IdentityException::PROVIDER_FAILED);
        $this->flow()->complete($user, $this->callbackRequest(['state' => $state, 'error' => 'access_denied']));
    }

    #[Test]
    public function unknownProviderIsRefused(): void
    {
        $user = $this->createUser('alice');

        $this->expectRefusal(IdentityException::PROVIDER_FAILED);
        $this->flow()->begin($user, 'does-not-exist');
    }
}
