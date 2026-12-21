<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

$ll = 'LLL:EXT:oauth2/Resources/Private/Language/locallang.xlf:';

/*
 * Rows of this table prove that an OAuth account may log in as a backend user.
 * They must therefore only ever be created by a completed OAuth round trip
 * (see \Mfc\OAuth2\DataHandler\IdentityGuard), never through a form.
 *
 * Deliberately no "deleted" and no "disable" column: removing an identity
 * must free its identifier, and a hidden row must not be resurrectable.
 */
return [
    'ctrl' => [
        'title' => $ll . 'table.identities',
        'label' => 'identifier',
        'label_alt' => 'provider',
        'label_alt_force' => false,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'adminOnly' => true,
        'rootLevel' => 1,
        'hideTable' => true,
        'iconfile' => 'EXT:oauth2/Resources/Public/Icons/right-to-bracket-solid.svg',
    ],
    'columns' => [
        'be_user' => [
            'config' => [
                'type' => 'passthrough',
            ],
        ],
        'provider' => [
            'label' => $ll . 'identities.provider',
            'config' => [
                'type' => 'input',
                'readOnly' => true,
            ],
        ],
        'identifier' => [
            'label' => $ll . 'identities.identifier',
            'config' => [
                'type' => 'input',
                'readOnly' => true,
            ],
        ],
        'last_login' => [
            'label' => $ll . 'identities.last_login',
            'config' => [
                'type' => 'datetime',
                'readOnly' => true,
                'searchable' => false,
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'provider, identifier, last_login'],
    ],
];
