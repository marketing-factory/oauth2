<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Identity;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Linking or unlinking identities changes who can log in as a user. A forgotten, hijacked or
 * long-running session must not be able to do that, so the session must stem from a recent login.
 * Sessions without a recorded login time (e.g. created before this extension version) count as stale.
 */
class SessionFreshness
{
    public const SESSION_KEY = 'tx_oauth2_login_at';

    public const DEFAULT_MAX_AGE = 900;

    public function __construct(private readonly ExtensionConfiguration $extensionConfiguration) {}

    public function markLogin(BackendUserAuthentication $user): void
    {
        $user->setAndSaveSessionData(self::SESSION_KEY, time());
    }

    public function isFresh(BackendUserAuthentication $user): bool
    {
        $loginAt = (int)$user->getSessionData(self::SESSION_KEY);
        $age = time() - $loginAt;
        return $loginAt > 0 && $age >= 0 && $age <= $this->maxAge();
    }

    public function assertFresh(BackendUserAuthentication $user): void
    {
        if (!$this->isFresh($user)) {
            throw new IdentityException(IdentityException::SESSION_NOT_FRESH, 3933609417);
        }
    }

    public function maxAge(): int
    {
        $max = (int)($this->extensionConfiguration->get('oauth2')['identityChangeMaxSessionAge'] ?? self::DEFAULT_MAX_AGE);
        return $max > 0 ? $max : self::DEFAULT_MAX_AGE;
    }
}
