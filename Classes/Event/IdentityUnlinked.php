<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Event;

final readonly class IdentityUnlinked
{
    public function __construct(
        public int $beUser,
        public string $provider,
        public string $identifier,
    ) {}
}
