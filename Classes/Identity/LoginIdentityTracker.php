<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Identity;

/**
 * Hands the identity a login was authenticated with from the authentication service
 * (which knows it) to the listener that creates the session record (which does not).
 *
 * The value is bound to the backend user it belongs to and can be taken only once,
 * so it can neither be attributed to another user nor to a later login.
 */
class LoginIdentityTracker
{
    /**
     * @var array<int, int> backend user uid => identity uid
     */
    private array $pending = [];

    public function remember(int $beUser, int $identityUid): void
    {
        $this->pending = [$beUser => $identityUid];
    }

    public function consume(int $beUser): ?int
    {
        $identityUid = $this->pending[$beUser] ?? null;
        $this->pending = [];
        return $identityUid;
    }
}
