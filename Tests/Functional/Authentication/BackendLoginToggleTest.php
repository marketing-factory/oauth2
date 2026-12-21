<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Functional\Authentication;

use Mfc\OAuth2\ResourceServer\Registry;
use Mfc\OAuth2\Tests\Functional\Fixtures\StubbedKeycloak;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Backend\Middleware\BackendUserAuthenticator;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Middleware\RequestTokenMiddleware;
use TYPO3\CMS\Core\Security\Nonce;
use TYPO3\CMS\Core\Security\RequestToken;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Drives the real backend authentication chain of the core
 * (RequestTokenMiddleware -> BackendUserAuthenticator -> BackendUserAuthentication::start())
 * with the extension setting "enableBackendLogin" switched off.
 *
 * Only the two HTTP calls to the provider are stubbed (StubbedKeycloak). The request token
 * and its nonce cookie are built the way the core login form builds them, which is what any
 * anonymous visitor of /typo3/login receives.
 */
final class BackendLoginToggleTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['beuser'];

    protected array $testExtensionsToLoad = ['mfc/oauth2'];

    protected array $configurationToUseInTestInstance = [
        // every refused login counts as a failed attempt; without this the core locks the
        // test client out after five of them
        'BE' => [
            'loginRateLimit' => 0,
        ],
        'EXTENSIONS' => [
            'oauth2' => [
                // OAuth2 backend login switched off: no login provider, no button
                'enableBackendLogin' => '0',
                'overrideUser' => '0',
                'linkExistingUsers' => '0',
                'backendUserRealNameFormat' => '%name%',
            ],
        ],
    ];

    private const PROFILE = [
        'sub' => 'mallory-sub',
        'preferred_username' => 'mallory',
        'email' => 'mallory@example.test',
        'name' => 'Mallory',
    ];

    private function registerKeycloak(bool $enabled): void
    {
        Registry::addServer('keycloak', 'Login with Keycloak', StubbedKeycloak::class, [
            'enabled' => $enabled,
            'arguments' => [
                'authServerUrl' => 'https://sso.example.com',
                'realm' => 'example',
                'clientId' => 'typo3',
                'clientSecret' => 'secret',
                'groupMapping' => null,
                'isAdmin' => null,
            ],
        ]);
    }

    /**
     * One GET /typo3/login request through the core middlewares that authenticate it.
     *
     * @param array<string, string> $query
     * @param array<string, string> $cookies
     * @return array{status: int, location: string, uid: int}
     */
    private function backendLoginRequest(array $query, array $cookies): array
    {
        $serverParams = ['HTTP_HOST' => 'example.com', 'HTTPS' => 'on', 'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET'];
        $request = (new ServerRequest('https://example.com/typo3/login?' . http_build_query($query), 'GET', 'php://temp', [], $serverParams))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', new NormalizedParams($serverParams, [], '/var/www/html/public/index.php', '/var/www/html/public/'))
            ->withAttribute('route', new Route('/login', ['access' => 'public', '_identifier' => 'login']))
            ->withQueryParams($query)
            ->withCookieParams($cookies);
        unset($GLOBALS['TYPO3_REQUEST'], $GLOBALS['BE_USER']);

        // records who is logged in once the core authentication has run
        $finalHandler = new class () implements RequestHandlerInterface {
            public int $uid = 0;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->uid = (int)($GLOBALS['BE_USER']->user['uid'] ?? 0);
                return new Response();
            }
        };
        $authenticator = GeneralUtility::makeInstance(BackendUserAuthenticator::class);
        $authenticationHandler = new class ($authenticator, $finalHandler) implements RequestHandlerInterface {
            public function __construct(private BackendUserAuthenticator $authenticator, private RequestHandlerInterface $next) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->authenticator->process($request, $this->next);
            }
        };

        try {
            $response = GeneralUtility::makeInstance(RequestTokenMiddleware::class)->process($request, $authenticationHandler);
        } catch (PropagateResponseException $exception) {
            // the login service redirects to the provider this way
            $response = $exception->getResponse();
        }
        return ['status' => $response->getStatusCode(), 'location' => $response->getHeaderLine('Location'), 'uid' => $finalHandler->uid];
    }

    /**
     * A request token for the backend login plus the nonce cookie that signs it,
     * built like the core login form (LoginController) does for every anonymous visitor.
     *
     * @return array{token: string, cookies: array<string, string>}
     */
    private function loginFormToken(): array
    {
        $nonce = Nonce::create();
        return [
            'token' => RequestToken::create('core/user-auth/be')->toHashSignedJwt($nonce),
            'cookies' => ['__Secure-typo3nonce_' . $nonce->getSigningIdentifier()->name => $nonce->toHashSignedJwt()],
        ];
    }

    private function countBackendUsers(): int
    {
        return (int)$this->get(ConnectionPool::class)->getConnectionForTable('be_users')->count('*', 'be_users', []);
    }

    private function setEnableBackendLogin(?string $value): void
    {
        if ($value === null) {
            unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2']['enableBackendLogin']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['oauth2']['enableBackendLogin'] = $value;
        }
    }

    /**
     * Login start, as the login button or a bookmarked link sends it.
     *
     * @return array{status: int, location: string, uid: int}
     */
    private function startLogin(bool $withRequestToken = true): array
    {
        $form = $this->loginFormToken();
        $query = ['login_status' => 'login', 'resource-server-identifier' => 'keycloak'];
        if ($withRequestToken) {
            $query['__RequestToken'] = $form['token'];
        }
        return $this->backendLoginRequest($query, $form['cookies']);
    }

    /**
     * Callback from the provider (state cookie as set by the start request).
     *
     * @return array{status: int, location: string, uid: int}
     */
    private function callbackLogin(bool $withRequestToken = true): array
    {
        StubbedKeycloak::$profile = self::PROFILE;
        $form = $this->loginFormToken();
        $query = ['login_status' => 'login', 'resource-server-identifier' => 'keycloak', 'state' => 'state', 'code' => 'code'];
        if ($withRequestToken) {
            $query['__RequestToken'] = $form['token'];
        }
        return $this->backendLoginRequest($query, $form['cookies'] + ['typo3_oauth2_state' => 'state']);
    }

    /**
     * @return array{start: array, callback: array}
     */
    private function oauthLogin(bool $withRequestToken): array
    {
        return ['start' => $this->startLogin($withRequestToken), 'callback' => $this->callbackLogin($withRequestToken)];
    }

    #[Test]
    public function oauthLoginProviderIsNotRegisteredWhenBackendLoginIsDisabled(): void
    {
        self::assertArrayNotHasKey(1529672977, $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['backend']['loginProviders'] ?? []);
    }

    #[Test]
    public function backendLoginIsRefusedWhenBackendLoginIsDisabled(): void
    {
        $this->registerKeycloak(true);

        $result = $this->oauthLogin(true);

        // one line with every observation, so a failure shows the whole flow
        $observed = sprintf(
            'enableBackendLogin=0: start %d -> "%s"; callback logged in uid=%d; be_users=%d',
            $result['start']['status'],
            $result['start']['location'],
            $result['callback']['uid'],
            $this->countBackendUsers()
        );
        self::assertStringNotContainsString('sso.example.com', $result['start']['location'], $observed);
        self::assertSame(0, $result['callback']['uid'], $observed);
        self::assertSame(0, $this->countBackendUsers(), $observed);
    }

    /**
     * Values the setting can hold. ext_localconf.php casts it to bool, so the login service
     * must read it the same way: the button and the login itself always agree.
     *
     * @return array<string, array{0: ?string, 1: bool}>
     */
    public static function enableBackendLoginValues(): array
    {
        return [
            'enabled "1"' => ['1', true],
            'disabled "0"' => ['0', false],
            'empty string' => ['', false],
            'missing' => [null, false],
        ];
    }

    #[Test]
    #[DataProvider('enableBackendLoginValues')]
    public function backendLoginFollowsEnableBackendLogin(?string $value, bool $loginExpected): void
    {
        $this->setEnableBackendLogin($value);
        $this->registerKeycloak(true);

        $result = $this->oauthLogin(true);

        if ($loginExpected) {
            self::assertStringContainsString('sso.example.com', $result['start']['location']);
            self::assertGreaterThan(0, $result['callback']['uid']);
            self::assertSame(1, $this->countBackendUsers());
        } else {
            self::assertStringNotContainsString('sso.example.com', $result['start']['location']);
            self::assertSame(0, $result['callback']['uid']);
            self::assertSame(0, $this->countBackendUsers());
        }
    }

    #[Test]
    public function bookmarkedLoginUrlDoesNotRedirectToProviderWhenBackendLoginIsDisabled(): void
    {
        // the login URL was bookmarked while the login was still enabled
        $this->registerKeycloak(true);

        $start = $this->startLogin();

        self::assertStringNotContainsString('sso.example.com', $start['location'], 'redirected to the provider: ' . $start['location']);
        self::assertSame(0, $start['uid']);
    }

    #[Test]
    public function loginInProgressIsRefusedWhenBackendLoginGetsDisabledBeforeTheCallback(): void
    {
        $this->setEnableBackendLogin('1');
        $this->registerKeycloak(true);

        // the user is sent to the provider while the login is enabled ...
        $start = $this->startLogin();
        self::assertStringContainsString('sso.example.com', $start['location']);

        // ... the administrator disables it while the user is at the provider ...
        $this->setEnableBackendLogin('0');

        // ... so the callback must not log in, nor create the backend user
        $callback = $this->callbackLogin();
        self::assertSame(0, $callback['uid']);
        self::assertSame(0, $this->countBackendUsers());
    }

    #[Test]
    public function loginInProgressSucceedsWhenBackendLoginStaysEnabled(): void
    {
        $this->setEnableBackendLogin('1');
        $this->registerKeycloak(true);

        $this->startLogin();
        $callback = $this->callbackLogin();

        self::assertGreaterThan(0, $callback['uid']);
        self::assertSame(1, $this->countBackendUsers());
    }

    #[Test]
    public function loginWorksAgainWhenBackendLoginIsEnabledAgain(): void
    {
        $this->registerKeycloak(true);
        self::assertSame(0, $this->oauthLogin(true)['callback']['uid']);

        $this->setEnableBackendLogin('1');
        $result = $this->oauthLogin(true);

        self::assertStringContainsString('sso.example.com', $result['start']['location']);
        self::assertGreaterThan(0, $result['callback']['uid']);
    }

    #[Test]
    public function controlLoginWithoutRequestTokenIsRefused(): void
    {
        // even with the OAuth2 backend login switched on, the core request token is required
        $this->setEnableBackendLogin('1');
        $this->registerKeycloak(true);

        $result = $this->oauthLogin(false);

        self::assertSame(0, $result['callback']['uid']);
        self::assertSame(0, $this->countBackendUsers());
    }

    #[Test]
    public function controlLoginThroughDisabledResourceServerIsRefused(): void
    {
        $this->setEnableBackendLogin('1');
        $this->registerKeycloak(false);

        $result = $this->oauthLogin(true);

        self::assertStringNotContainsString('sso.example.com', $result['start']['location']);
        self::assertSame(0, $result['callback']['uid']);
        self::assertSame(0, $this->countBackendUsers());
    }
}
