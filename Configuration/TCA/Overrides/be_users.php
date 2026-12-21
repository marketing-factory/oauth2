<?php

declare(strict_types=1);

/*
 * This file is part of the package mfd/typo3-fal-checker.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */
use Mfc\OAuth2\Form\UserSettingsIdentities;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

/*
 * This file is part of the package mfd/typo3-fal-checker.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

defined('TYPO3') || die();

call_user_func(function (): void {

    $ll = 'LLL:EXT:oauth2/Resources/Private/Language/locallang.xlf:';

    $columns = [
        'oauth_identities' => [
            'exclude' => 1,
            'label' => $ll . 'columnLabel.oauth_identities',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_oauth2_identities',
                'foreign_field' => 'be_user',
                'maxitems' => 100,
                'appearance' => [
                    'collapseAll' => true,
                    'expandSingle' => true,
                    'useSortable' => false,
                    'showNewRecordLink' => false,
                    'showSynchronizationLink' => false,
                    'showAllLocalizationLink' => false,
                    'showPossibleLocalizationRecords' => false,
                    'enabledControls' => [
                        'info' => true,
                        'new' => false,
                        'dragdrop' => false,
                        'sort' => false,
                        'hide' => false,
                        'delete' => true,
                        'localize' => false,
                    ],
                ],
            ],
        ],
    ];

    ExtensionManagementUtility::addTCAcolumns('be_users', $columns);
    ExtensionManagementUtility::addToAllTCAtypes('be_users', 'oauth_identities');

    // User settings: TYPO3 v14 has a TCA based API, v13 only knows the global array
    if (method_exists(ExtensionManagementUtility::class, 'addUserSetting')) {
        ExtensionManagementUtility::addUserSetting(
            'oauth2Identities',
            [
                'label' => $ll . 'usersettings.oauth_identities',
                'config' => [
                    'type' => 'none',
                    'renderType' => 'oauth2Identities',
                ],
            ],
            'after:mfaProviders'
        );
    } else {
        $GLOBALS['TYPO3_USER_SETTINGS']['columns']['oauth2Identities'] = [
            'type' => 'user',
            'userFunc' => UserSettingsIdentities::class . '->renderLegacy',
            'label' => $ll . 'usersettings.oauth_identities',
        ];
        ExtensionManagementUtility::addFieldsToUserSettings('oauth2Identities', 'after:mfaProviders');
    }

});
