<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Unit\ResourceServer;

use Mfc\OAuth2\ResourceServer\Keycloak;
use PHPUnit\Framework\Attributes\Test;
use Stevenmaguire\OAuth2\Client\Provider\KeycloakResourceOwner;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class KeycloakTest extends UnitTestCase
{
    private function createServer(?callable $isAdmin): Keycloak
    {
        $server = (new \ReflectionClass(Keycloak::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Keycloak::class, 'isAdmin'))->setValue($server, $isAdmin);
        return $server;
    }

    #[Test]
    public function nobodyIsAdminWithoutIsAdminCallable(): void
    {
        $owner = new KeycloakResourceOwner(['sub' => '1', 'groups' => ['typo3-admins']]);

        self::assertFalse($this->createServer(null)->userShouldBeAdmin($owner));
    }

    #[Test]
    public function adminStatusIsDecidedByIsAdminCallable(): void
    {
        $server = $this->createServer(static fn(array $groups): bool => in_array('typo3-admins', $groups, true));

        self::assertTrue($server->userShouldBeAdmin(new KeycloakResourceOwner(['sub' => '1', 'groups' => ['typo3-admins']])));
        self::assertFalse($server->userShouldBeAdmin(new KeycloakResourceOwner(['sub' => '2'])));
    }
}
