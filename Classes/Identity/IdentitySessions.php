<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Identity;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Session\Backend\DatabaseSessionBackend;
use TYPO3\CMS\Core\Session\SessionManager;
use TYPO3\CMS\Core\Session\UserSession;

/**
 * Knows which OAuth identity a backend session was created with, and ends sessions
 * when that identity is removed.
 *
 * The identity is stored in the server-side session record, so the browser cannot change it.
 * It is for display, audit and revocation only, never for access decisions: whether an
 * identity still exists is always answered by tx_oauth2_identities.
 */
class IdentitySessions implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const SESSION_KEY = 'tx_oauth2_identity';

    public function __construct(private readonly SessionManager $sessionManager) {}

    /**
     * @param int|null $identityUid null for logins that did not use an identity (e.g. password)
     */
    public function mark(BackendUserAuthentication $user, ?int $identityUid): void
    {
        $user->setAndSaveSessionData(self::SESSION_KEY, $identityUid);
    }

    public function identityOf(BackendUserAuthentication $user): ?int
    {
        $identityUid = (int)$user->getSessionData(self::SESSION_KEY);
        return $identityUid > 0 ? $identityUid : null;
    }

    /**
     * Ends the sessions of a user that were created with the given identity, and the ones of which
     * the origin is unknown (created before the extension recorded it). Sessions of other identities
     * and password logins stay.
     *
     * @param string|null $keepSessionId identifier of a session that must survive, i.e. the one of the
     *                                   user who removes their own identity right now
     * @return int number of ended sessions
     */
    public function revoke(int $beUser, int $identityUid, ?string $keepSessionId = null): int
    {
        $backend = $this->sessionManager->getSessionBackend('BE');
        $keepHash = $keepSessionId !== null && $backend instanceof DatabaseSessionBackend ? $backend->hash($keepSessionId) : null;

        $revoked = 0;
        foreach ($backend->getAll() as $record) {
            if ((int)($record['ses_userid'] ?? 0) !== $beUser || ($keepHash !== null && $record['ses_id'] === $keepHash)) {
                continue;
            }
            $session = UserSession::createFromRecord((string)$record['ses_id'], $record);
            $usedIdentity = (int)$session->get(self::SESSION_KEY);
            $originKnown = $session->get(SessionFreshness::SESSION_KEY) !== null;
            if ($usedIdentity === $identityUid || !$originKnown) {
                $backend->remove((string)$record['ses_id']);
                $revoked++;
            }
        }

        if ($revoked > 0) {
            $this->logger?->notice('Ended backend sessions of a removed OAuth identity', [
                'be_user' => $beUser,
                'identity' => $identityUid,
                'sessions' => $revoked,
            ]);
        }
        return $revoked;
    }
}
