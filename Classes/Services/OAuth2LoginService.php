<?php

declare(strict_types=1);

/*
 * This file is part of the package mfd/typo3-fal-checker.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Services;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\Event\UserLoginAttempted;
use Mfc\OAuth2\Event\UserProfileUpdated;
use Mfc\OAuth2\Identity\LoginIdentityTracker;
use Mfc\OAuth2\ResourceServer\AbstractResourceServer;
use Mfc\OAuth2\ResourceServer\Registry;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\HttpFoundation\Cookie;
use TYPO3\CMS\Core\Authentication\AbstractAuthenticationService;
use TYPO3\CMS\Core\Authentication\AbstractUserAuthentication;
use TYPO3\CMS\Core\Authentication\LoginType;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\QueryHelper;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Security\RequestToken;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class OAuth2LoginService extends AbstractAuthenticationService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private array $extensionConfig;

    private ?AccessToken $accessToken = null;

    private ?AbstractResourceServer $resourceServer = null;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly ConnectionPool $connectionPool,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly PasswordHashFactory $passwordHashFactory,
        private readonly IdentityRepository $identityRepository,
        private readonly LoginIdentityTracker $loginIdentityTracker,
    ) {
        $this->extensionConfig = $extensionConfiguration->get('oauth2');
    }

    /**
     * @param string $mode
     * @param array $loginData
     * @param array $authInfo
     * @param AbstractUserAuthentication $pObj
     */
    public function initAuth($mode, $loginData, $authInfo, $pObj): void
    {
        $this->pObj = $pObj;
        // subtype
        $this->mode = $mode;
        $this->login = $loginData;
        $this->authInfo = $authInfo;
        $this->authInfo['db_groups']['table'] = (($mode == 'getUserBE') ? 'be_groups' : 'fe_groups');
        $this->db_user = $this->authInfo['db_user'];

    }

    public function getUser(): ?array
    {
        if (LoginType::tryFrom($this->login['status'] ?? '') !== LoginType::LOGIN) {
            return null;
        }

        // "enableBackendLogin" switches the OAuth2 backend login off as a whole. ext_localconf.php then
        // does not register the login provider, so logins must be refused as well: ones started by URL
        // (bookmark) as well as ones in progress when the setting gets switched off. Read on every call
        // (not from the snapshot above), so it also holds for long-running PHP processes. Same cast as
        // in ext_localconf.php, so button and login always agree.
        if (!(bool)($this->extensionConfiguration->get('oauth2')['enableBackendLogin'] ?? false)) {
            $this->logger->info('OAuth2 backend login refused: the extension setting "enableBackendLogin" is disabled.');
            return null;
        }

        $request = $this->getRequest();

        if (!$this->initializeResourceServer($request) instanceof AbstractResourceServer) {
            return null;
        }

        $state = $request->getQueryParams()['state'] ?? '';
        if ($state === '') {
            $this->sendOAuthRedirect();
        } elseif ($this->isOAuthRedirectRequest($state)) {
            $this->accessToken = $this->getAccessToken($request);
            if (($resourceOwner = $this->getResourceOwner($this->accessToken)) instanceof ResourceOwnerInterface) {
                return $this->findOrCreateUserByResourceOwner($resourceOwner);
            }
        }
        return null;
    }

    public function authUser(array $userRecord): int
    {
        $result = 100;

        // Check if $this->resourceServer is already instantiated
        // (this indicates that we were previously in the getUser() function)
        if ($this->resourceServer instanceof AbstractResourceServer) {
            $resourceOwner = $this->accessToken instanceof AccessToken
                ? $this->getResourceOwner($this->accessToken)
                : null;

            if ($resourceOwner instanceof ResourceOwnerInterface) {
                // the record must have one of its identities linked to exactly the OAuth account that is logging in
                $identity = $this->identityRepository->findByIdentifier($this->resourceServer->getOAuthIdentifier($resourceOwner));
                if (
                    $identity !== null
                    && (int)$identity['be_user'] === (int)($userRecord['uid'] ?? 0)
                    && $this->resourceServer->userIsActive($resourceOwner)
                ) {
                    $event = $this->eventDispatcher->dispatch(new UserLoginAttempted($resourceOwner, $userRecord));
                    if (!$event->isDenied()) {
                        $this->identityRepository->touchLastLogin((int)$identity['uid']);
                        $this->loginIdentityTracker->remember((int)$userRecord['uid'], (int)$identity['uid']);
                        $result = 200;
                    }
                }
            }
        }

        return $result;
    }

    protected function initializeResourceServer(ServerRequestInterface $request): ?AbstractResourceServer
    {
        try {
            $resourceServerIdentifier = $request->getQueryParams()['resource-server-identifier']
                ?? $request->getParsedBody()['resource-server-identifier']
                ?? null;

            if ($resourceServerIdentifier === null) {
                return null;
            }

            $this->resourceServer = Registry::getResourceServerInstance($resourceServerIdentifier);
        } catch (\Exception $exception) {
            $this->logger->error($exception->getMessage());
        }
        return $this->resourceServer;
    }

    protected function sendOAuthRedirect(): void
    {
        [$authorizationUrl, $oauth2state, $nonceCookie] = $this->resourceServer->getAuthorizationUrl();

        $request = $this->getRequest();
        $normalizedParams = $request->getAttribute('normalizedParams');
        $secure = $normalizedParams instanceof NormalizedParams && $normalizedParams->isHttps();
        $path = $normalizedParams instanceof NormalizedParams ? $normalizedParams->getSitePath() : '/';
        $stateCookie = new Cookie('typo3_oauth2_state', $oauth2state, 0, $path, null, $secure, true, false, Cookie::SAMESITE_LAX);

        $response = $this->responseFactory
            ->createResponse(303)
            ->withAddedHeader('location', $authorizationUrl)
            ->withAddedHeader('Set-Cookie', (string)$nonceCookie)
            ->withAddedHeader('Set-Cookie', (string)$stateCookie);

        throw new PropagateResponseException($response, 2606115161);
    }

    protected function isOAuthRedirectRequest(string $state): bool
    {
        $cookieState = $this->getRequest()->getCookieParams()['typo3_oauth2_state'] ?? null;
        return $cookieState !== null && $state === $cookieState;
    }

    protected function getAccessToken(ServerRequestInterface $request): ?AccessToken
    {
        $accessToken = null;
        try {
            $requestToken = $request->getQueryParams()[RequestToken::PARAM_NAME];
            $token = $this->resourceServer
                ->getOAuthProvider($requestToken)
                ->getAccessToken(
                    'authorization_code',
                    [
                        'code' => $request->getQueryParams()['code'] ?? '',
                    ]
                );
            if ($token instanceof AccessToken) {
                $accessToken = $token;
            }
        } catch (\Exception $exception) {
            $this->logger->error($exception->getMessage());
        }
        return $accessToken;
    }

    protected function getResourceOwner(AccessToken $accessToken): ?ResourceOwnerInterface
    {
        $record = null;
        if ($this->accessToken instanceof AccessToken) {
            try {
                $record = $this->resourceServer
                    ->getOAuthProvider()
                    ->getResourceOwner($accessToken);
            } catch (\Exception $exception) {
                $this->logger->error($exception->getMessage());
            }
        }
        return $record;
    }

    protected function findOrCreateUserByResourceOwner(ResourceOwnerInterface $user): ?array
    {
        // Try to find the user first by its OAuth Identifier
        $record = $this->findUserByOauthIdentifier($user);

        $linkingExistingUser = false;
        if ($record === null || $record === []) {
            // Username and e-mail are chosen by the account holder at the provider and
            // are no proof of identity, so existing users are only linked on explicit opt-in
            $record = $this->findUserByUsernameOrEmail($user);

            if ($record !== null && $record !== []) {
                $alreadyLinked = $this->identityRepository->countByUser((int)$record['uid']) > 0;
                $linkingEnabled = (bool)($this->extensionConfig['linkExistingUsers'] ?? false);
                if ($alreadyLinked || !$linkingEnabled) {
                    $this->logger->warning(
                        sprintf(
                            'Refused to link OAuth account "%s" to existing user "%s": %s',
                            $this->resourceServer->getOAuthIdentifier($user),
                            $record['username'],
                            $alreadyLinked
                                ? 'the user already has a linked OAuth account'
                                : 'linking of existing users is disabled (extension setting "linkExistingUsers")'
                        )
                    );
                    return null;
                }
                $linkingExistingUser = true;
                $this->logger->warning(
                    'Linking an existing user by username/e-mail is DEPRECATED and insecure unless the provider '
                    . 'guarantees that both cannot be chosen or changed by the account holder. '
                    . 'Let users link their accounts in the "OAuth2 identities" user setting instead '
                    . 'and disable "linkExistingUsers".'
                );
            }
        }

        try {
            if ($record !== null && $record !== []) {
                // previous user record found
                $this->updateFoundUser($user, $record);
                if ($linkingExistingUser) {
                    $this->identityRepository->insertForNewUser(
                        (int)$record['uid'],
                        $this->resourceServer->getProviderName(),
                        $this->resourceServer->getOAuthIdentifier($user)
                    );
                }
                return $this->findUserByOauthIdentifier($user);
            }
            // previous user record not found, insert a new record
            $this->createUser($user);
        } catch (UniqueConstraintViolationException) {
            // a concurrent login claimed the identifier first, the unique index decides
            $this->logger->warning('Refused to link OAuth account: identifier is already in use', ['identifier' => $this->resourceServer->getOAuthIdentifier($user)]);
            return null;
        }

        return $this->findUserByOauthIdentifier($user);
    }

    protected function findUserByUsername(string $username): ?array
    {
        $user = null;
        if ($username !== '' && $username !== '0') {
            $queryBuilder = $this->getQueryBuilderForTable($this->db_user['table']);

            $constraints = array_filter([
                $this->db_user['enable_clause'] ?? '',
                $queryBuilder->expr()->eq(
                    $this->db_user['username_column'],
                    $queryBuilder->createNamedParameter($username)
                ),
            ]);

            $user = $queryBuilder
                ->select('*')
                ->from($this->db_user['table'])
                ->where(...$constraints)
                ->executeQuery()
                ->fetchAssociative();
        }
        return $user;
    }

    protected function findUserByOauthIdentifier(ResourceOwnerInterface $user): ?array
    {
        $identity = $this->identityRepository->findByIdentifier($this->resourceServer->getOAuthIdentifier($user));
        if ($identity === null) {
            return [];
        }

        $queryBuilder = $this->getQueryBuilderForTable($this->authInfo['db_user']['table']);
        $result = $queryBuilder
            ->select('*')
            ->from($this->authInfo['db_user']['table'])
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter((int)$identity['be_user'], Connection::PARAM_INT)),
                ...array_filter([
                    QueryHelper::stripLogicalOperatorPrefix($this->authInfo['db_user']['check_pid_clause'] ?? ''),
                    $this->authInfo['db_user']['enable_clause'] ?? '',
                ])
            )
            ->executeQuery()
            ->fetchAssociative();
        return $result ?: [];
    }

    protected function findUserByUsernameOrEmail(ResourceOwnerInterface $user): ?array
    {
        $queryBuilder = $this->getQueryBuilderForTable($this->authInfo['db_user']['table']);

        // an empty value must never match users that have no username or e-mail
        $identities = [];
        foreach (['username' => $this->resourceServer->getUsernameFromUser($user), 'email' => $this->resourceServer->getEmailFromUser($user)] as $column => $value) {
            if (trim($value) !== '') {
                $identities[] = $queryBuilder->expr()->eq($column, $queryBuilder->createNamedParameter($value));
            }
        }
        if ($identities === []) {
            return [];
        }

        $result = $queryBuilder
            ->select('*')
            ->from($this->authInfo['db_user']['table'])
            ->where(
                $queryBuilder->expr()->or(...$identities),
                ...array_filter([
                    QueryHelper::stripLogicalOperatorPrefix($this->authInfo['db_user']['check_pid_clause'] ?? ''),
                    $this->authInfo['db_user']['enable_clause'] ?? '',
                ])
            )
            ->executeQuery()
            ->fetchAssociative();
        return $result ?: [];
    }

    protected function createUser(ResourceOwnerInterface $user): void
    {
        $loginType = ApplicationType::fromRequest($this->getRequest())->isBackend() ? 'BE' : 'FE';
        $saltingInstance = $this->passwordHashFactory
            ->getDefaultHashInstance($loginType);

        $record = [
            'crdate' => time(),
            'tstamp' => time(),
            'admin' => (int)$this->resourceServer->userShouldBeAdmin($user),
            'disable' => 0,
            'starttime' => 0,
            'endtime' => 0,
            'password' => $saltingInstance->getHashedPassword(bin2hex(random_bytes(32))),
            'realName' => $this->generateRealName($this->extensionConfig['backendUserRealNameFormat'] ?? '%name%', $user->toArray()),
        ];

        $expirationDate = null; //$this->resourceServer->userExpiresAt($user);
        if ($expirationDate instanceof \DateTime) {
            $record['endtime'] = $expirationDate->format('U');
        }

        $record = $this->resourceServer->updateUserRecord($user, $record, $this->authInfo, $saltingInstance);

        $userProfileUpdated = new UserProfileUpdated($user, $record);
        $this->eventDispatcher->dispatch($userProfileUpdated);
        $record = $userProfileUpdated->userRecord;

        $connection = $this->connectionPool->getConnectionForTable($this->authInfo['db_user']['table']);
        $connection->transactional(function () use ($connection, $record, $user): void {
            $connection->insert($this->authInfo['db_user']['table'], $record);
            $this->identityRepository->insertForNewUser(
                (int)$connection->lastInsertId(),
                $this->resourceServer->getProviderName(),
                $this->resourceServer->getOAuthIdentifier($user)
            );
        });
    }

    protected function updateFoundUser(ResourceOwnerInterface $user, array $record): void
    {
        if ($this->extensionConfig['overrideUser']) {
            $this->resourceServer->loadUserDetails($user);

            $record = array_merge(
                $record,
                [
                    'admin' => (int)$this->resourceServer->userShouldBeAdmin($user),
                    'disable' => 0,
                    'starttime' => 0,
                    'endtime' => 0,
                    'realName' => $this->generateRealName($this->extensionConfig['backendUserRealNameFormat'] ?? '%name%', $user->toArray()),
                ]
            );

            if (ExtensionManagementUtility::isLoaded('be_secure_pw')) {
                $record['tx_besecurepw_lastpwchange'] = time();
            }

            $expirationDate = null; //$this->resourceServer->userExpiresAt($user);
            if ($expirationDate instanceof \DateTime) {
                $record['endtime'] = $expirationDate->format('U');
            }

            $record = $this->resourceServer->updateUserRecord($user, $record, $this->authInfo);
        }

        $userProfileUpdated = new UserProfileUpdated($user, $record);
        $this->eventDispatcher->dispatch($userProfileUpdated);
        $record = $userProfileUpdated->userRecord;

        // update user record
        $queryBuilder = $this->getQueryBuilderForTable($this->authInfo['db_user']['table']);
        $queryBuilder
            ->update($this->authInfo['db_user']['table'])
            ->where(
                $queryBuilder->expr()->eq(
                    'uid',
                    $queryBuilder->createNamedParameter($record['uid'])
                )
            );

        foreach ($record as $key => $value) {
            // legacy column and inline counter are not ours to write here
            if (in_array($key, ['oauth_identifier', 'oauth_identities'], true)) {
                continue;
            }
            $type = Connection::PARAM_STR;
            if ($key === 'uc') {
                $type = Connection::PARAM_LOB;
            }
            $queryBuilder->set($key, $value, true, $type);
        }

        $queryBuilder->executeStatement();
    }

    protected function getRequest(): ServerRequestInterface
    {
        return $GLOBALS['TYPO3_REQUEST'];
    }

    protected function getQueryBuilderForTable(string $table): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder
            ->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        return $queryBuilder;
    }

    private function generateRealName(string $format, array $userdata): string
    {
        $values = [];

        if (preg_match_all('/%(\w+)%/', $format, $matches) === 0) {
            return '';
        }

        foreach ($matches[0] as $placeholder) {
            $key = trim($placeholder, '%');

            if (isset($userdata[$key]) && $userdata[$key] !== '') {
                $values[$placeholder] = $userdata[$key];
            } else {
                $format = str_replace([$placeholder, '()'], '', $format);
            }
        }

        return str_replace(array_keys($values), $values, $format);
    }
}
