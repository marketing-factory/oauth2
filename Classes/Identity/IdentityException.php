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
 * A link or unlink request was refused. The reason is for logs and tests; user facing
 * messages deliberately do not reveal, e.g., which other account owns an identity.
 */
final class IdentityException extends \RuntimeException
{
    public const SESSION_NOT_FRESH = 'session_not_fresh';
    public const FLOW_INVALID = 'flow_invalid';
    public const PROVIDER_FAILED = 'provider_failed';
    public const ACCOUNT_INACTIVE = 'account_inactive';
    public const LIMIT_REACHED = 'limit_reached';
    public const ALREADY_LINKED = 'already_linked';
    public const OWNED_BY_OTHER = 'owned_by_other';
    public const DENIED = 'denied';
    public const NOT_FOUND = 'not_found';
    public const LAST_IDENTITY = 'last_identity';
    public const WRITE_FAILED = 'write_failed';

    public function __construct(public readonly string $reason, int $code = 1766000000)
    {
        parent::__construct($reason, $code);
    }
}
