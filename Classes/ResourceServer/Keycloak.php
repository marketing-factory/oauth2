<?php

declare(strict_types=1);

/*
 * This file is part of the package mfd/typo3-fal-checker.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\ResourceServer;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Stevenmaguire\OAuth2\Client\Provider\Keycloak as KeycloakOAuthProvider;
use Stevenmaguire\OAuth2\Client\Provider\KeycloakResourceOwner;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashInterface;

class Keycloak extends AbstractResourceServer
{
    private AbstractProvider $oauthProvider;

    private readonly array $oauthProviderConfiguration;

    private readonly int $userOption;

    private bool $userDetailsLoaded = false;
    /**
     * @var list<string>
     */
    private readonly array $keycloakScopes;

    private $mapKeycloakGroups;
    private $isAdmin;

    public function __construct(array $arguments)
    {
        $this->providerName = $arguments['providerName'];
        $this->keycloakScopes = $arguments['keycloakScopes'] ?? [];
        $this->userOption = (int)($arguments['keycloakUserOption'] ?? 0);
        $this->mapKeycloakGroups = is_callable($arguments['groupMapping'])
            ? $arguments['groupMapping']
            : static fn(array $groups): array => [];
        $this->isAdmin = is_callable($arguments['isAdmin'] ?? null)
            ? $arguments['isAdmin']
            : null;

        $this->linkMode = (bool)($arguments['linkMode'] ?? false);
        [$redirectUri] = $this->getRedirectUri($this->providerName);
        $this->oauthProviderConfiguration = [
            'authServerUrl' => $arguments['authServerUrl'],
            'realm' => $arguments['realm'],
            'clientId' => $arguments['clientId'],
            'clientSecret' => $arguments['clientSecret'],
            'redirectUri' => $redirectUri,
        ];

        $this->oauthProvider = new KeycloakOAuthProvider($this->oauthProviderConfiguration);
    }

    public static function getDefaultDisplayName(): string
    {
        return 'Keycloak';
    }

    public function getOAuthProvider(string $requestToken = ''): AbstractProvider
    {
        if ($requestToken !== '') {
            [$redirectUri] = $this->getRedirectUri($this->providerName, false, $requestToken);

            $oauthProviderConfiguration = array_merge(
                $this->oauthProviderConfiguration,
                ['redirectUri' => $redirectUri]
            );
            $this->oauthProvider = new KeycloakOAuthProvider($oauthProviderConfiguration);
        }
        return $this->oauthProvider;
    }

    public function getAuthorizationUrl(): array
    {
        [$redirectUri, $nonceCookie] = $this->getRedirectUri($this->providerName, true);

        $oauthProviderConfiguration = array_merge(
            $this->oauthProviderConfiguration,
            ['redirectUri' => $redirectUri]
        );
        $this->oauthProvider = new KeycloakOAuthProvider($oauthProviderConfiguration);

        return [
            $this->oauthProvider->getAuthorizationUrl([ 'scope' => ['profile', 'email', 'openid', ...$this->keycloakScopes] ]),
            $this->oauthProvider->getState(),
            $nonceCookie,
        ];
    }

    public function userShouldBeAdmin(ResourceOwnerInterface $user): bool
    {
        // admin rights are granted only through an explicitly configured callable
        if (!is_callable($this->isAdmin)) {
            return false;
        }

        return (bool)call_user_func($this->isAdmin, $user->toArray()['groups'] ?? []);
    }

    public function userExpiresAt(ResourceOwnerInterface $user): ?\DateTime
    {
        return null;
    }

    public function userIsActive(ResourceOwnerInterface $user): bool
    {
        return true;
    }

    public function getOAuthIdentifier(ResourceOwnerInterface $user): string
    {
        return $this->providerName . '|' . $user->getId();
    }

    public function loadUserDetails(ResourceOwnerInterface $user): void
    {
        if ($this->userDetailsLoaded) {
            return;
        }

        if (!$user instanceof KeycloakResourceOwner) {
            throw new \InvalidArgumentException(
                'Resource owner "' . $user->getId() . '" is no suitable Keycloak resource owner',
                2571410682
            );
        }

        $this->userDetailsLoaded = true;
    }

    public function getUsernameFromUser(ResourceOwnerInterface $user): string
    {
        /** @var KeycloakResourceOwner $user */
        return $user->getUsername();
    }

    public function getEmailFromUser(ResourceOwnerInterface $user): string
    {
        /** @var KeycloakResourceOwner $user */
        return $user->getEmail();
    }

    public function updateUserRecord(
        ResourceOwnerInterface $user,
        ?array $currentRecord = null,
        array $authenticationInformation = [],
        ?PasswordHashInterface $saltingInstance = null
    ): array {
        $userData = $user->toArray();

        if (!is_array($currentRecord)) {
            $currentRecord = [
                'pid' => 0,
                'password' => $saltingInstance->getHashedPassword(bin2hex(random_bytes(32))),
            ];
        }

        if (is_callable($this->isAdmin)) {
            $currentRecord['admin'] = call_user_func($this->isAdmin, $userData['groups'] ?? []) ? 1 : 0;
        }

        /** @var KeycloakResourceOwner $user */
        return array_merge(
            $currentRecord,
            [
                'email' => $user->getEmail(),
                'username' => $this->getUsernameFromUser($user),
                'usergroup' => implode(',', call_user_func($this->mapKeycloakGroups, $userData['groups'] ?? [])),
                'options' => $this->userOption,
            ]
        );
    }
}
