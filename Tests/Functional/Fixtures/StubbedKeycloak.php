<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Functional\Fixtures;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Token\AccessToken;
use Mfc\OAuth2\ResourceServer\Keycloak;
use Stevenmaguire\OAuth2\Client\Provider\Keycloak as KeycloakProvider;
use Stevenmaguire\OAuth2\Client\Provider\KeycloakResourceOwner;

/**
 * The real Keycloak resource server, except that the two HTTP calls to the
 * provider (token exchange and user info) are replaced by a given profile.
 */
final class StubbedKeycloak extends Keycloak
{
    /**
     * Profile the "provider" returns for the account that is logging in
     */
    public static array $profile = [];

    public function getOAuthProvider(string $requestToken = ''): AbstractProvider
    {
        return new class () extends KeycloakProvider {
            public function __construct() {}

            public function getAccessToken($grant, array $options = []): AccessToken
            {
                return new AccessToken(['access_token' => 'stubbed']);
            }

            public function getResourceOwner(AccessToken $token): KeycloakResourceOwner
            {
                return new KeycloakResourceOwner(StubbedKeycloak::$profile);
            }
        };
    }
}
