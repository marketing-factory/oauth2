<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Mfc\OAuth2\Controller\IdentityController;
use Mfc\OAuth2\ResourceServer\AbstractResourceServer;

return [
    /*
     * Redirect URI the OAuth provider sends the browser back to when a logged-in user links an identity.
     *
     * It is "public" because the provider cannot carry a backend request token, so the core
     * does neither require a token nor a login for it. The controller therefore checks the login itself
     * and protects the request with a state stored in the user's server-side session.
     * "refresh-cross-site" makes the browser repeat the request same-site, otherwise the
     * SameSite=strict session cookie is not sent when the provider redirects back.
     */
    AbstractResourceServer::LINK_CALLBACK_ROUTE => [
        'path' => '/oauth2/identity/callback',
        'access' => 'public',
        'referrer' => 'refresh-cross-site',
        'methods' => ['GET'],
        'target' => IdentityController::class . '::callbackAction',
    ],
];
