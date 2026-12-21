<?php

declare(strict_types=1);

/*
 * This file is part of the package mfd/typo3-fal-checker.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

defined('TYPO3') || die();

\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addService(
    'oauth2',
    'auth',
    \Mfc\OAuth2\Services\OAuth2LoginService::class,
    [
        'title' => 'OAuth Authentication',
        'description' => 'OAuth authentication service for backend users',
        'subtype' => 'getUserBE,authUserBE',
        'available' => true,
        'priority' => 75,
        'quality' => 50,
        'os' => '',
        'exec' => '',
        'className' => \Mfc\OAuth2\Services\OAuth2LoginService::class,
    ]
);

// identities may only be created by a completed OAuth round trip, see IdentityGuard
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass'][1766000000] = \Mfc\OAuth2\DataHandler\IdentityGuard::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass'][1766000000] = \Mfc\OAuth2\DataHandler\IdentityGuard::class;

$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['nodeRegistry'][1766000000] = [
    'nodeName' => 'oauth2Identities',
    'priority' => 40,
    'class' => \Mfc\OAuth2\Form\UserSettingsIdentities::class,
];

$enableBackendLogin = (bool)\TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(
    \TYPO3\CMS\Core\Configuration\ExtensionConfiguration::class
)->get('oauth2', 'enableBackendLogin');

if ($enableBackendLogin) {
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['backend']['loginProviders'][1529672977] = [
        'provider' => \Mfc\OAuth2\LoginProvider\OAuth2LoginProvider::class,
        'sorting' => 25,
        'iconIdentifier' => 'mfc-oauth2-login',
        'label' => 'LLL:EXT:oauth2/Resources/Private/Language/locallang.xlf:oauth2.login.link',
    ];
}
