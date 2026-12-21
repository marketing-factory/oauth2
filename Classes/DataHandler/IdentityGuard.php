<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\DataHandler;

use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\Identity\IdentitySessions;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\DataHandling\DataHandler;

/**
 * Security boundary of the identity table.
 *
 * A row in tx_oauth2_identities lets an OAuth account log in as a backend user, so it may
 * only come from a completed OAuth round trip. Even admins must not be able to add, change,
 * copy or move identities through DataHandler (form post, API, import). They can only delete.
 * Our own services mark exactly one DataHandler instance as authorized.
 */
final class IdentityGuard implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(private readonly IdentitySessions $identitySessions) {}

    /**
     * @var \WeakMap<DataHandler, true>|null
     */
    private static ?\WeakMap $authorized = null;

    public static function authorize(DataHandler $dataHandler): void
    {
        self::$authorized ??= new \WeakMap();
        self::$authorized[$dataHandler] = true;
    }

    private function isAuthorized(DataHandler $dataHandler): bool
    {
        return self::$authorized instanceof \WeakMap && isset(self::$authorized[$dataHandler]);
    }

    public function processDatamap_beforeStart(DataHandler $dataHandler): void
    {
        if ($this->isAuthorized($dataHandler)) {
            return;
        }

        if (isset($dataHandler->datamap[IdentityRepository::TABLE])) {
            $this->warn('Rejected a datamap for ' . IdentityRepository::TABLE, $dataHandler->datamap[IdentityRepository::TABLE]);
            unset($dataHandler->datamap[IdentityRepository::TABLE]);
        }

        // the inline field on be_users carries the list of child uids, writing it could re-parent identities
        foreach ($dataHandler->datamap['be_users'] ?? [] as $id => $fields) {
            if (array_key_exists('oauth_identities', $fields)) {
                $this->warn('Rejected a write to be_users.oauth_identities of user ' . $id, $fields);
                unset($dataHandler->datamap['be_users'][$id]['oauth_identities']);
            }
        }
    }

    public function processCmdmap_beforeStart(DataHandler $dataHandler): void
    {
        if ($this->isAuthorized($dataHandler)) {
            return;
        }

        foreach ($dataHandler->cmdmap[IdentityRepository::TABLE] ?? [] as $id => $commands) {
            foreach (array_keys($commands) as $command) {
                // deleting is the one thing admins may do
                if ($command !== 'delete') {
                    $this->warn(sprintf('Rejected command "%s" for %s:%s', $command, IdentityRepository::TABLE, $id), []);
                    unset($dataHandler->cmdmap[IdentityRepository::TABLE][$id][$command]);
                }
            }
        }
    }

    /**
     * Deleting an identity may leave a user without any login method. That is the admin's call, but it is logged.
     */
    public function processCmdmap_deleteAction(string $table, int|string $id, array $recordToDelete, bool &$recordWasDeleted, DataHandler $dataHandler): void
    {
        if ($table !== IdentityRepository::TABLE) {
            return;
        }
        $this->logger?->notice('OAuth identity deleted', [
            'identity' => $id,
            'be_user' => $recordToDelete['be_user'] ?? null,
            'identifier' => $recordToDelete['identifier'] ?? null,
            'actor' => $dataHandler->BE_USER->user['uid'] ?? null,
        ]);

        // a removed identity must not keep working through sessions it has created. Applies to unlinking
        // by the user, to deletion by an admin and to deleting the user alike. Who removes their own identity
        // keeps the session they are acting in.
        $beUser = (int)($recordToDelete['be_user'] ?? 0);
        $actor = $dataHandler->BE_USER;
        $keep = (int)($actor->user['uid'] ?? 0) === $beUser ? $actor->getSession()->getIdentifier() : null;
        $this->identitySessions->revoke($beUser, (int)$id, $keep);
    }

    /**
     * @param array<mixed> $context
     */
    private function warn(string $message, array $context): void
    {
        $this->logger?->warning($message, [
            'fields' => array_keys($context),
            'actor' => $GLOBALS['BE_USER']->user['uid'] ?? null,
        ]);
    }
}
