<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Mfc\OAuth2\Controller\IdentityController;

/*
 * Reached from the "OAuth2 identities" entry in the user settings, not from the module menu.
 * All write routes are POST, backend routes carry a CSRF token that is validated per route.
 */
return [
    'user_oauth2_identities' => [
        'parent' => 'user',
        'access' => 'user',
        'path' => '/module/user/oauth2-identities',
        'iconIdentifier' => 'mfc-oauth2-login',
        'labels' => 'LLL:EXT:oauth2/Resources/Private/Language/locallang_mod.xlf',
        'appearance' => [
            'renderInModuleMenu' => false,
        ],
        'routes' => [
            '_default' => [
                'target' => IdentityController::class . '::listAction',
                'methods' => ['GET'],
            ],
            'start' => [
                'target' => IdentityController::class . '::startAction',
                'methods' => ['POST'],
            ],
            'unlink' => [
                'target' => IdentityController::class . '::unlinkAction',
                'methods' => ['POST'],
            ],
        ],
    ],
];
