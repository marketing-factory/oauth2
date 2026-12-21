<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Identity;

use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Mfc\OAuth2\DataHandler\IdentityGuard;
use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\Event\IdentityLinked;
use Mfc\OAuth2\Event\IdentityLinking;
use Mfc\OAuth2\Event\IdentityUnlinked;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Links and unlinks OAuth identities of the backend user that is currently logged in.
 *
 * Linking and unlinking are strictly separate operations. There is no "move".
 * Callers must have proven the identity (completed OAuth round trip, see LinkFlow)
 * and must have checked the session (see SessionFreshness) before calling link().
 */
class IdentityManager implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const DEFAULT_MAX_IDENTITIES = 5;

    public function __construct(
        private readonly IdentityRepository $repository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    public function link(BackendUserAuthentication $actor, string $provider, string $identifier, ResourceOwnerInterface $resourceOwner): void
    {
        $beUser = (int)($actor->user['uid'] ?? 0);
        if ($beUser <= 0 || $identifier === '' || $provider === '') {
            throw new IdentityException(IdentityException::FLOW_INVALID, 3248197829);
        }

        $context = ['be_user' => $beUser, 'provider' => $provider, 'identifier' => $identifier];

        if ($this->repository->countByUser($beUser) >= $this->maxIdentities()) {
            $this->refuse(IdentityException::LIMIT_REACHED, $context);
        }

        $existing = $this->repository->findByIdentifier($identifier);
        if ($existing !== null) {
            // never move an identity, whoever owns it
            $reason = (int)$existing['be_user'] === $beUser ? IdentityException::ALREADY_LINKED : IdentityException::OWNED_BY_OTHER;
            $this->refuse($reason, $context + ['owner' => (int)$existing['be_user']]);
        }

        $event = $this->eventDispatcher->dispatch(new IdentityLinking($resourceOwner, $actor->user, $provider, $identifier));
        if ($event->isDenied()) {
            $this->refuse(IdentityException::DENIED, $context);
        }

        try {
            $this->runDataHandler($actor, [
                IdentityRepository::TABLE => [
                    'NEW1' => [
                        'pid' => 0,
                        'be_user' => $beUser,
                        'provider' => $provider,
                        'identifier' => $identifier,
                        'last_login' => 0,
                    ],
                ],
            ], []);
        } catch (\Throwable $exception) {
            // a concurrent request that linked the same identifier first ends up here (unique index)
            $this->refuse(IdentityException::WRITE_FAILED, $context + ['error' => $exception->getMessage()]);
        }

        $stored = $this->repository->findByIdentifier($identifier);
        if ($stored === null || (int)$stored['be_user'] !== $beUser) {
            $this->refuse(IdentityException::WRITE_FAILED, $context);
        }
        $this->repository->syncCounter($beUser);

        $this->logger?->notice('OAuth identity linked', $context);
        $this->eventDispatcher->dispatch(new IdentityLinked($beUser, $provider, $identifier));
    }

    public function unlink(BackendUserAuthentication $actor, int $identityUid): void
    {
        $beUser = (int)($actor->user['uid'] ?? 0);
        // the owner is part of the lookup, a user can never unlink somebody else's identity
        $identity = $beUser > 0 ? $this->repository->findOneOfUser($beUser, $identityUid) : null;
        $context = ['be_user' => $beUser, 'identity' => $identityUid];
        if ($identity === null) {
            $this->refuse(IdentityException::NOT_FOUND, $context);
        }

        // OAuth users have no usable password, removing the last identity would lock them out
        if ($this->repository->countByUser($beUser) <= 1) {
            $this->refuse(IdentityException::LAST_IDENTITY, $context);
        }

        try {
            $this->runDataHandler($actor, [], [IdentityRepository::TABLE => [$identityUid => ['delete' => 1]]]);
        } catch (\Throwable $exception) {
            $this->refuse(IdentityException::WRITE_FAILED, $context + ['error' => $exception->getMessage()]);
        }

        if ($this->repository->findOneOfUser($beUser, $identityUid) !== null) {
            $this->refuse(IdentityException::WRITE_FAILED, $context);
        }
        $this->repository->syncCounter($beUser);

        $this->logger?->notice('OAuth identity unlinked', $context + ['identifier' => $identity['identifier']]);
        $this->eventDispatcher->dispatch(new IdentityUnlinked($beUser, (string)$identity['provider'], (string)$identity['identifier']));
    }

    private function maxIdentities(): int
    {
        $max = (int)($this->extensionConfiguration->get('oauth2')['maxIdentitiesPerUser'] ?? self::DEFAULT_MAX_IDENTITIES);
        return $max > 0 ? $max : self::DEFAULT_MAX_IDENTITIES;
    }

    /**
     * Non-admins may not write to the admin-only table. The DataHandler gets a copy of the
     * acting user flagged as admin (same uid, so log and history are attributed correctly).
     * The ownership and last-identity rules were enforced before, and IdentityGuard only
     * lets this one DataHandler instance write.
     *
     * @param array<string, mixed> $datamap
     * @param array<string, mixed> $cmdmap
     */
    private function runDataHandler(BackendUserAuthentication $actor, array $datamap, array $cmdmap): void
    {
        $elevated = clone $actor;
        $elevated->user['admin'] = 1;

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        IdentityGuard::authorize($dataHandler);
        $dataHandler->start($datamap, $cmdmap, $elevated);
        if ($datamap !== []) {
            $dataHandler->process_datamap();
        }
        if ($cmdmap !== []) {
            $dataHandler->process_cmdmap();
        }
        if ($dataHandler->errorLog !== []) {
            throw new \RuntimeException(implode('; ', $dataHandler->errorLog), 1766000001);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function refuse(string $reason, array $context): never
    {
        $this->logger?->warning('Refused OAuth identity change: ' . $reason, $context);
        throw new IdentityException($reason, 6325534387);
    }
}
