<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Unit\ResourceServer;

use Mfc\OAuth2\Exceptions\NotRegisteredException;
use Mfc\OAuth2\ResourceServer\GitLab;
use Mfc\OAuth2\ResourceServer\Keycloak;
use Mfc\OAuth2\ResourceServer\Registry;
use Mfc\OAuth2\ResourceServer\ResourceServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RegistryTest extends TestCase
{
    protected function setUp(): void
    {
        Registry::reset();
    }

    protected function tearDown(): void
    {
        Registry::reset();
    }

    public static function notEnabledOptions(): array
    {
        return [
            'enabled false' => [['enabled' => false, 'arguments' => []]],
            'enabled missing' => [['arguments' => []]],
        ];
    }

    #[Test]
    #[DataProvider('notEnabledOptions')]
    public function disabledServerIsRefused(array $options): void
    {
        Registry::addServer('gitlab', 'GitLab', GitLab::class, $options);

        $this->expectException(NotRegisteredException::class);
        $this->expectExceptionCode(1795527060);
        Registry::getResourceServerInstance('gitlab');
    }

    #[Test]
    public function disabledServerIsNotListed(): void
    {
        Registry::addServer('gitlab', 'GitLab', GitLab::class, ['enabled' => false, 'arguments' => []]);

        self::assertSame([], Registry::getAvailableResourceServers());
    }

    #[Test]
    public function unregisteredServerIsRefused(): void
    {
        $this->expectException(NotRegisteredException::class);
        Registry::getResourceServerInstance('nope');
    }

    #[Test]
    public function configuredDisplayNameIsUsed(): void
    {
        Registry::addServer('gitlab', 'Login with GitLab', GitLab::class, ['enabled' => true, 'displayName' => ' Company GitLab ', 'arguments' => []]);

        self::assertSame('Company GitLab', Registry::getDisplayName('gitlab'));
        self::assertSame('Company GitLab', Registry::getAvailableResourceServers()[0]['displayName']);
    }

    #[Test]
    public function displayNameFallsBackToTheGenericNameOfTheImplementation(): void
    {
        Registry::addServer('gitlab', 'Login with GitLab', GitLab::class, ['enabled' => true, 'displayName' => '  ', 'arguments' => []]);
        Registry::addServer('keycloak', 'Login with SSO', Keycloak::class, ['enabled' => true, 'arguments' => []]);

        self::assertSame('GitLab', Registry::getDisplayName('gitlab'));
        self::assertSame('Keycloak', Registry::getDisplayName('keycloak'));
    }

    #[Test]
    public function implementationWithoutGenericNameFallsBackToTheLoginTitle(): void
    {
        $className = $this->createMock(ResourceServerInterface::class)::class;
        Registry::addServer('custom', 'Login with Custom', $className, ['enabled' => true, 'arguments' => []]);
        Registry::addServer('untitled', '', $className, ['enabled' => true, 'arguments' => []]);

        self::assertSame('Login with Custom', Registry::getDisplayName('custom'));
        self::assertSame('untitled', Registry::getDisplayName('untitled'));
    }

    #[Test]
    public function displayNameOfDisabledAndUnknownServers(): void
    {
        Registry::addServer('gitlab', 'Login with GitLab', GitLab::class, ['enabled' => false, 'displayName' => 'Old GitLab', 'arguments' => []]);

        self::assertSame('Old GitLab', Registry::getDisplayName('gitlab'));
        self::assertSame('gone', Registry::getDisplayName('gone'));
    }

    #[Test]
    public function loginTitleStaysUntouched(): void
    {
        Registry::addServer('gitlab', 'Login with GitLab', GitLab::class, ['enabled' => true, 'displayName' => 'Company GitLab', 'arguments' => []]);

        self::assertSame('Login with GitLab', Registry::getAvailableResourceServers()[0]['title']);
    }
}
