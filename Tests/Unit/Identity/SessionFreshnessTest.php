<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Unit\Identity;

use Mfc\OAuth2\Identity\IdentityException;
use Mfc\OAuth2\Identity\SessionFreshness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class SessionFreshnessTest extends UnitTestCase
{
    private function create(mixed $loginAt, array $config = []): array
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn($config);
        $user = $this->createMock(BackendUserAuthentication::class);
        $user->method('getSessionData')->with(SessionFreshness::SESSION_KEY)->willReturn($loginAt);
        return [new SessionFreshness($extensionConfiguration), $user];
    }

    public static function sessions(): iterable
    {
        yield 'just logged in' => [time(), [], true];
        yield 'within the limit' => [time() - 800, [], true];
        yield 'too old' => [time() - 901, [], false];
        yield 'limit is configurable' => [time() - 100, ['identityChangeMaxSessionAge' => '60'], false];
        yield 'no login time recorded' => [null, [], false];
        yield 'zero login time' => [0, [], false];
        yield 'login time in the future' => [time() + 3600, [], false];
        yield 'invalid limit falls back to default' => [time() - 10, ['identityChangeMaxSessionAge' => '-5'], true];
    }

    #[Test]
    #[DataProvider('sessions')]
    public function freshnessIsDecidedByLoginAge(mixed $loginAt, array $config, bool $expected): void
    {
        [$freshness, $user] = $this->create($loginAt, $config);

        self::assertSame($expected, $freshness->isFresh($user));
    }

    #[Test]
    public function staleSessionIsRejected(): void
    {
        [$freshness, $user] = $this->create(null);

        $this->expectException(IdentityException::class);
        $this->expectExceptionMessage(IdentityException::SESSION_NOT_FRESH);
        $freshness->assertFresh($user);
    }
}
