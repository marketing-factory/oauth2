<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Identity;

use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Mfc\OAuth2\ResourceServer\AbstractResourceServer;
use Mfc\OAuth2\ResourceServer\Registry;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * The OAuth round trip that proves that the logged-in user controls an OAuth account.
 *
 * The state lives in the server-side backend session, not in a cookie: it is bound to the session
 * and to the user, usable once and short-lived. A callback that arrives with an attacker's
 * code/state (login CSRF) cannot match it and is refused.
 */
class LinkFlow implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const SESSION_KEY = 'tx_oauth2_link';

    public const TTL = 600;

    public function __construct(private readonly SessionFreshness $sessionFreshness) {}

    /**
     * @return string URL to send the user to
     */
    public function begin(BackendUserAuthentication $user, string $providerIdentifier): string
    {
        $this->sessionFreshness->assertFresh($user);
        $server = $this->server($providerIdentifier);

        [$authorizationUrl, $state] = $server->getAuthorizationUrl();
        $user->setAndSaveSessionData(self::SESSION_KEY, [
            'state' => $state,
            'provider' => $providerIdentifier,
            'user' => (int)$user->user['uid'],
            'expires' => time() + self::TTL,
        ]);

        return $authorizationUrl;
    }

    /**
     * @return array{provider: string, server: AbstractResourceServer, owner: ResourceOwnerInterface}
     */
    public function complete(BackendUserAuthentication $user, ServerRequestInterface $request): array
    {
        $pending = $user->getSessionData(self::SESSION_KEY);
        // single use: whatever happens next, this attempt is over
        $user->setAndSaveSessionData(self::SESSION_KEY, null);

        $query = $request->getQueryParams();
        $state = $query['state'] ?? null;
        if (
            !is_array($pending)
            || !is_string($state) || $state === ''
            || !is_string($pending['state'] ?? null)
            || !hash_equals($pending['state'], $state)
            || (int)($pending['user'] ?? 0) !== (int)($user->user['uid'] ?? -1)
            || (int)($pending['expires'] ?? 0) < time()
        ) {
            $this->logger?->warning('Rejected OAuth link callback with unknown, expired or foreign state', [
                'be_user' => $user->user['uid'] ?? null,
            ]);
            throw new IdentityException(IdentityException::FLOW_INVALID, 5900737760);
        }

        // the session must still be fresh when the identity is attached, not only when the flow started
        $this->sessionFreshness->assertFresh($user);

        if (isset($query['error']) || !is_string($query['code'] ?? null) || $query['code'] === '') {
            throw new IdentityException(IdentityException::PROVIDER_FAILED, 6293464565);
        }

        $provider = (string)$pending['provider'];
        $server = $this->server($provider);
        try {
            $oauthProvider = $server->getOAuthProvider();
            $token = $oauthProvider->getAccessToken('authorization_code', ['code' => $query['code']]);
            $owner = $oauthProvider->getResourceOwner($token);
        } catch (\Throwable $exception) {
            $this->logger?->error($exception->getMessage());
            throw new IdentityException(IdentityException::PROVIDER_FAILED, 7748988119);
        }

        if (!$server->userIsActive($owner)) {
            throw new IdentityException(IdentityException::ACCOUNT_INACTIVE, 5140661093);
        }

        return ['provider' => $provider, 'server' => $server, 'owner' => $owner];
    }

    private function server(string $providerIdentifier): AbstractResourceServer
    {
        try {
            return Registry::getResourceServerInstance($providerIdentifier, true);
        } catch (\Exception $exception) {
            $this->logger?->error($exception->getMessage());
            throw new IdentityException(IdentityException::PROVIDER_FAILED, 9321102320);
        }
    }
}
