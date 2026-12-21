<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Controller;

use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\Identity\IdentityException;
use Mfc\OAuth2\Identity\IdentityManager;
use Mfc\OAuth2\Identity\IdentitySessions;
use Mfc\OAuth2\Identity\LinkFlow;
use Mfc\OAuth2\Identity\SessionFreshness;
use Mfc\OAuth2\ResourceServer\Registry;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Lets a backend user manage their own OAuth identities: list, link and unlink.
 * Only the logged-in user's own identities are ever read or changed here.
 */
final class IdentityController implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const LL = 'LLL:EXT:oauth2/Resources/Private/Language/locallang.xlf:';

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly UriBuilder $uriBuilder,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly IdentityRepository $repository,
        private readonly IdentityManager $manager,
        private readonly LinkFlow $linkFlow,
        private readonly SessionFreshness $sessionFreshness,
        private readonly IdentitySessions $identitySessions,
        private readonly FlashMessageService $flashMessageService,
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    public function listAction(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->getBackendUser();
        $identities = $this->repository->findByUser((int)$user->user['uid']);
        $providers = [];
        foreach (Registry::getAvailableResourceServers() as $provider) {
            $providers[$provider['identifier']] = $provider['displayName'];
        }
        foreach ($identities as &$identity) {
            // also resolves providers that are registered but disabled
            $identity['providerTitle'] = Registry::getDisplayName((string)$identity['provider']);
        }
        unset($identity);

        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $moduleTemplate->setTitle($this->translate('identities.module.title'));
        $moduleTemplate->assignMultiple([
            'identities' => $identities,
            'currentIdentity' => $this->identitySessions->identityOf($user),
            'providers' => array_map(
                static fn(string $identifier, string $title): array => ['identifier' => $identifier, 'title' => $title],
                array_keys($providers),
                array_values($providers)
            ),
            'canUnlink' => count($identities) > 1,
            'isFresh' => $this->sessionFreshness->isFresh($user),
            'maxAgeMinutes' => (int)ceil($this->sessionFreshness->maxAge() / 60),
            'startUri' => (string)$this->uriBuilder->buildUriFromRoute('user_oauth2_identities.start'),
            'unlinkUri' => (string)$this->uriBuilder->buildUriFromRoute('user_oauth2_identities.unlink'),
        ]);
        return $moduleTemplate->renderResponse('Identities/List');
    }

    public function startAction(ServerRequestInterface $request): ResponseInterface
    {
        $provider = $request->getParsedBody()['provider'] ?? '';
        // the module script asks for JSON to be able to leave the backend iframe, see link-identity.js
        $json = str_contains($request->getHeaderLine('Accept'), 'application/json');
        try {
            if (!is_string($provider) || $provider === '') {
                throw new IdentityException(IdentityException::FLOW_INVALID, 1817425375);
            }
            $url = $this->linkFlow->begin($this->getBackendUser(), $provider);
        } catch (IdentityException $exception) {
            $response = $this->redirectToList($exception);
            return $json ? $this->json($response->getHeaderLine('Location'), false) : $response;
        }
        return $json ? $this->json($url, true) : $this->redirect($url);
    }

    /**
     * Redirect target of the OAuth provider. Public route, see Configuration/Backend/Routes.php
     */
    public function callbackAction(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->getBackendUserOrNull();
        if (!$user instanceof BackendUserAuthentication) {
            // not (or no longer) logged in: there is nobody to link to
            return $this->redirect((string)$this->uriBuilder->buildUriFromRoute('login'));
        }

        try {
            $result = $this->linkFlow->complete($user, $request);
            $this->manager->link(
                $user,
                $result['provider'],
                $result['server']->getOAuthIdentifier($result['owner']),
                $result['owner']
            );
        } catch (IdentityException $exception) {
            return $this->redirectToList($exception);
        }
        return $this->redirectToList(null, 'identities.flash.linked');
    }

    public function unlinkAction(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->getBackendUser();
        $identityUid = $request->getParsedBody()['identity'] ?? null;
        try {
            if (!is_string($identityUid) && !is_int($identityUid) || (int)$identityUid <= 0) {
                throw new IdentityException(IdentityException::FLOW_INVALID, 5165428379);
            }
            $this->sessionFreshness->assertFresh($user);
            $this->manager->unlink($user, (int)$identityUid);
        } catch (IdentityException $exception) {
            return $this->redirectToList($exception);
        }
        return $this->redirectToList(null, 'identities.flash.unlinked');
    }

    private function redirectToList(?IdentityException $exception, string $successKey = ''): ResponseInterface
    {
        $message = $exception instanceof IdentityException
            ? new FlashMessage($this->translate('identities.error.' . $exception->reason), $this->translate('identities.flash.failed'), ContextualFeedbackSeverity::ERROR, true)
            : new FlashMessage($this->translate($successKey), '', ContextualFeedbackSeverity::OK, true);
        $this->flashMessageService->getMessageQueueByIdentifier()->enqueue($message);

        return $this->redirect((string)$this->uriBuilder->buildUriFromRoute('user_oauth2_identities'));
    }

    private function json(string $url, bool $external): ResponseInterface
    {
        $response = new JsonResponse(['url' => $url, 'external' => $external]);
        return $response->withHeader('Cache-Control', 'no-store');
    }

    private function redirect(string $url): ResponseInterface
    {
        return $this->responseFactory->createResponse(303)->withHeader('Location', $url);
    }

    private function translate(string $key): string
    {
        // the callback is a public route, the core has not set up a language service for it
        $user = $this->getBackendUserOrNull();
        $languageService = $user instanceof BackendUserAuthentication
            ? $this->languageServiceFactory->createFromUserPreferences($user)
            : $this->languageServiceFactory->create('default');
        return $languageService->sL(self::LL . $key) ?: $key;
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $this->getBackendUserOrNull() ?? throw new \RuntimeException('No backend user', 1766000002);
    }

    private function getBackendUserOrNull(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        return $user instanceof BackendUserAuthentication && (int)($user->user['uid'] ?? 0) > 0 ? $user : null;
    }
}
