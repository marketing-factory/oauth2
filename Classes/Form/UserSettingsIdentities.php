<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Form;

use Mfc\OAuth2\Domain\IdentityRepository;
use Mfc\OAuth2\ResourceServer\Registry;
use TYPO3\CMS\Backend\Form\Element\AbstractFormElement;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * "OAuth2 identities" entry of the user settings: shows which accounts are linked and
 * points to the module that manages them. Nothing is changed here, the user settings form
 * is a single POST that cannot carry the separate link and unlink requests.
 *
 * TYPO3 v14 renders this as form element (renderType "oauth2Identities"),
 * TYPO3 v13 calls renderLegacy() as "user" field.
 */
class UserSettingsIdentities extends AbstractFormElement
{
    public function __construct(private readonly LanguageServiceFactory $languageServiceFactory, private readonly UriBuilder $uriBuilder) {}
    public function render(): array
    {
        $resultArray = $this->initializeResultArray();
        $resultArray['html'] = $this->wrapWithFieldsetAndLegend($this->renderHtml($this->getBackendUser()));
        return $resultArray;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function renderLegacy(array $parameters = []): string
    {
        return $this->renderHtml($GLOBALS['BE_USER']);
    }

    private function renderHtml(BackendUserAuthentication $user): string
    {
        $languageService = $this->languageServiceFactory->createFromUserPreferences($user);
        $ll = 'LLL:EXT:oauth2/Resources/Private/Language/locallang.xlf:';

        $identities = GeneralUtility::makeInstance(IdentityRepository::class)->findByUser((int)$user->user['uid']);

        $html = '<div class="form-control-wrap">';
        if ($identities === []) {
            $html .= '<p>' . htmlspecialchars($languageService->sL($ll . 'identities.none')) . '</p>';
        } else {
            $html .= '<ul class="list-unstyled">';
            foreach ($identities as $identity) {
                $html .= '<li><span class="badge badge-info">'
                    . htmlspecialchars(Registry::getDisplayName((string)$identity['provider']))
                    . '</span> <code>' . htmlspecialchars((string)$identity['identifier']) . '</code></li>';
            }
            $html .= '</ul>';
        }
        $uri = (string)$this->uriBuilder->buildUriFromRoute('user_oauth2_identities');
        $html .= '<a href="' . htmlspecialchars($uri) . '" class="btn btn-default">'
            . htmlspecialchars($languageService->sL($ll . 'usersettings.oauth_identities.manage'))
            . '</a></div>';

        return $html;
    }
}
