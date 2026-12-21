<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Unit\Services;

use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\Identity\LoginIdentityTracker;
use Mfc\OAuth2\ResourceServer\GitLab;
use Mfc\OAuth2\Services\OAuth2LoginService;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class OAuth2LoginServiceTest extends UnitTestCase
{
    private GitLab $resourceServer;

    private IdentityRepository $repository;

    private LoginIdentityTracker $tracker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createMock(IdentityRepository::class);
        $this->tracker = new LoginIdentityTracker();
        $this->resourceServer = $this->createMock(GitLab::class);
        $this->resourceServer->method('getOAuthIdentifier')
            ->willReturnCallback(static fn(ResourceOwnerInterface $user): string => 'gitlab|' . $user->getId());
        $this->resourceServer->method('userIsActive')->willReturn(true);
    }

    private function createService(array $config, ?array $recordByUsername): object
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn($config);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnArgument(0);

        $service = new class (
            $this->createMock(ResponseFactoryInterface::class),
            $extensionConfiguration,
            $this->createMock(ConnectionPool::class),
            $dispatcher,
            $this->createMock(PasswordHashFactory::class),
            $this->repository,
            $this->tracker
        ) extends OAuth2LoginService {
            public array $created = [];
            public array $updated = [];
            public ?array $recordByUsername = null;
            public ?ResourceOwnerInterface $owner = null;
            public ?GitLab $server = null;

            public function link(ResourceOwnerInterface $user): ?array
            {
                return $this->findOrCreateUserByResourceOwner($user);
            }

            protected function findUserByOauthIdentifier(ResourceOwnerInterface $user): ?array
            {
                $identifier = $this->server->getOAuthIdentifier($user);
                foreach ([...$this->updated, ...$this->created] as $record) {
                    if ($record['identifier'] === $identifier) {
                        return $record;
                    }
                }
                return [];
            }

            protected function findUserByUsernameOrEmail(ResourceOwnerInterface $user): ?array
            {
                return $this->recordByUsername ?? [];
            }

            protected function updateFoundUser(ResourceOwnerInterface $user, array $record): void
            {
                $this->updated[] = [...$record, 'identifier' => $this->server->getOAuthIdentifier($user)];
            }

            protected function createUser(ResourceOwnerInterface $user): void
            {
                $this->created[] = ['uid' => 99, 'identifier' => $this->server->getOAuthIdentifier($user)];
            }

            protected function getResourceOwner(AccessToken $accessToken): ?ResourceOwnerInterface
            {
                return $this->owner;
            }
        };
        $service->setLogger(new NullLogger());
        $service->recordByUsername = $recordByUsername;
        $service->server = $this->resourceServer;
        (new \ReflectionProperty(OAuth2LoginService::class, 'resourceServer'))->setValue($service, $this->resourceServer);
        return $service;
    }

    #[Test]
    public function existingUserIsNotLinkedByDefault(): void
    {
        $service = $this->createService([], ['uid' => 1, 'username' => 'alice']);

        self::assertNull($service->link(new GenericResourceOwner(['id' => 'eve'], 'id')));
        self::assertSame([], $service->updated);
        self::assertSame([], $service->created);
    }

    #[Test]
    public function userLinkedToAnotherAccountIsNeverRelinked(): void
    {
        $this->repository->method('countByUser')->willReturn(1);
        $service = $this->createService(['linkExistingUsers' => 1], ['uid' => 1, 'username' => 'alice']);

        self::assertNull($service->link(new GenericResourceOwner(['id' => 'eve'], 'id')));
        self::assertSame([], $service->updated);
    }

    #[Test]
    public function existingUserIsLinkedWhenEnabled(): void
    {
        $service = $this->createService(['linkExistingUsers' => 1], ['uid' => 1, 'username' => 'alice']);

        $record = $service->link(new GenericResourceOwner(['id' => 'alice'], 'id'));

        self::assertSame('gitlab|alice', $record['identifier']);
    }

    #[Test]
    public function recordOfAnotherOAuthAccountIsNotAuthenticated(): void
    {
        $this->repository->method('findByIdentifier')->willReturnCallback(
            static fn(string $identifier): ?array => $identifier === 'gitlab|eve' ? ['uid' => 7, 'be_user' => 2] : null
        );
        $service = $this->createService([], null);
        $service->owner = new GenericResourceOwner(['id' => 'eve'], 'id');
        (new \ReflectionProperty(OAuth2LoginService::class, 'accessToken'))->setValue($service, new AccessToken(['access_token' => 'x']));

        // eve is linked to user 2 only
        self::assertSame(100, $service->authUser(['uid' => 1]));
        self::assertNull($this->tracker->consume(1));
        self::assertSame(200, $service->authUser(['uid' => 2]));
        // the login remembers which identity it used
        self::assertSame(7, $this->tracker->consume(2));
    }

    #[Test]
    public function unlinkedOAuthAccountIsNotAuthenticated(): void
    {
        $this->repository->method('findByIdentifier')->willReturn(null);
        $service = $this->createService([], null);
        $service->owner = new GenericResourceOwner(['id' => 'eve'], 'id');
        (new \ReflectionProperty(OAuth2LoginService::class, 'accessToken'))->setValue($service, new AccessToken(['access_token' => 'x']));

        self::assertSame(100, $service->authUser(['uid' => 1]));
    }
}
