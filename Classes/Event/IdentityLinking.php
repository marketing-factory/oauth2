<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Event;

use League\OAuth2\Client\Provider\ResourceOwnerInterface;

/**
 * Dispatched when a logged-in backend user is about to link an OAuth identity to their
 * account, after the provider confirmed the account is active. Listeners can veto.
 */
final class IdentityLinking
{
    private bool $denied = false;

    public function __construct(
        public readonly ResourceOwnerInterface $resourceOwner,
        public readonly array $userRecord,
        public readonly string $provider,
        public readonly string $identifier,
    ) {}

    public function deny(): void
    {
        $this->denied = true;
    }

    public function isDenied(): bool
    {
        return $this->denied;
    }
}
