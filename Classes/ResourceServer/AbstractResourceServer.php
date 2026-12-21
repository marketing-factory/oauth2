<?php

declare(strict_types=1);

/*
 * This file is part of the package mfd/typo3-fal-checker.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\ResourceServer;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Cookie;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\SecurityAspect;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Http\CookieHeaderTrait;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequestFactory;
use TYPO3\CMS\Core\Routing\BackendEntryPointResolver;
use TYPO3\CMS\Core\Security\Nonce;
use TYPO3\CMS\Core\Security\RequestToken;
use TYPO3\CMS\Core\Utility\GeneralUtility;

abstract class AbstractResourceServer implements ResourceServerInterface
{
    use CookieHeaderTrait;

    protected const COOKIE_PREFIX = 'typo3nonce_';

    protected const SECURE_PREFIX = '__Secure-';

    /**
     * Name of the backend route that receives the provider's redirect when an
     * already logged-in user links an additional identity (not when logging in).
     */
    public const LINK_CALLBACK_ROUTE = 'oauth2_identity_link_callback';

    /**
     * Set from the "linkMode" argument. In link mode the redirect URI is the link callback
     * route (no request token, no nonce cookie): the callback is protected by a state that
     * is stored in the user's server-side session instead.
     */
    protected bool $linkMode = false;

    protected string $providerName = '';

    /**
     * Generic name of this kind of provider, shown in the backend when the registration has no "displayName".
     * Override it in implementations, e.g. "GitLab".
     */
    public static function getDefaultDisplayName(): string
    {
        $parts = explode('\\', static::class);
        return end($parts);
    }

    /**
     * Identifier the server is registered under, e.g. "keycloak". Stored with each linked identity.
     */
    public function getProviderName(): string
    {
        return $this->providerName;
    }

    protected function getRedirectUri(
        string $resourceServerIdentifier,
        bool $withRequestToken = false,
        $requestToken = ''
    ): array {
        $cookie = null;
        $requestTokenParameter = '';

        if ($this->linkMode) {
            $uri = (string)GeneralUtility::makeInstance(UriBuilder::class)
                ->buildUriFromRoute(self::LINK_CALLBACK_ROUTE, [], UriBuilder::ABSOLUTE_URL);
            return [$uri, null];
        }

        if ($withRequestToken) {
            [$requestTokenParameter, $cookie] = $this->getRequestTokenParameter();
        } elseif ($requestToken !== '') {
            $requestTokenParameter = '&' . RequestToken::PARAM_NAME . '=' . $requestToken;
        }

        // Respects a custom backend entry point ($GLOBALS['TYPO3_CONF_VARS']['BE']['entryPoint'])
        // and installations in a subdirectory, and avoids calling locationHeaderUrl()
        // without a request, which is deprecated since TYPO3 v14.
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $redirectUri = (string)GeneralUtility::makeInstance(BackendEntryPointResolver::class)->getUriFromRequest(
            $request instanceof ServerRequestInterface ? $request : ServerRequestFactory::fromGlobals(),
            'index.php?loginProvider=1529672977'
            . '&login_status=login'
            . '&resource-server-identifier=' . $resourceServerIdentifier
            . $requestTokenParameter
        );

        return [$redirectUri, $cookie];
    }

    protected function getRequestTokenParameter(): array
    {
        $request = $this->getRequest();
        $loginType = ApplicationType::fromRequest($request)->isBackend() ? 'BE' : 'FE';
        $requestToken = RequestToken::create('core/user-auth/' . strtolower($loginType));

        $context = GeneralUtility::makeInstance(Context::class);
        $securityAspect = SecurityAspect::provideIn($context);
        $signingType = 'nonce';
        $signingProvider = $securityAspect->getSigningSecretResolver()->findByType($signingType);

        $nonce = $signingProvider->provideSigningSecret();
        $jwt = $requestToken->toHashSignedJwt($nonce);

        // needed to get a cookie stored as lax
        $cookie = $this->getNonceCookie($nonce, $request, $loginType);
        $requestTokenParameter = '&' . RequestToken::PARAM_NAME . '=' . $jwt;

        return [$requestTokenParameter, $cookie];
    }

    protected function getNonceCookie(
        Nonce $nonce,
        ServerRequestInterface $request,
        string $loginType
    ): Cookie {
        $cookieSameSite = $this->sanitizeSameSiteCookieValue(
            strtolower($GLOBALS['TYPO3_CONF_VARS'][$loginType]['cookieSameSite'] ?? Cookie::SAMESITE_STRICT)
        );

        $secure = $this->isHttps($request);
        $normalizedParams = $request->getAttribute('normalizedParams');
        $path = $normalizedParams->getSitePath();
        $securePrefix = $secure ? self::SECURE_PREFIX : '';
        $cookiePrefix = $securePrefix . self::COOKIE_PREFIX;

        $createCookie = static fn(string $name, string $value, int $expire): Cookie => new Cookie(
            $name,
            $value,
            $expire,
            $path,
            null,
            $secure,
            true,
            false,
            $cookieSameSite
        );
        return $createCookie($cookiePrefix . $nonce->getSigningIdentifier()->name, $nonce->toHashSignedJwt(), 0);
    }

    protected function isHttps(ServerRequestInterface $request): bool
    {
        $normalizedParams = $request->getAttribute('normalizedParams');
        return $normalizedParams instanceof NormalizedParams && $normalizedParams->isHttps();
    }

    protected function getRequest(): ServerRequestInterface
    {
        return $GLOBALS['TYPO3_REQUEST'];
    }
}
