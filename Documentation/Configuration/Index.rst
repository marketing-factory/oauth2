.. include:: ../Includes.txt

.. _configuration:


Configuration
=============

To add an OAuth2 server for login, we recommend you create your own little extension, use your existing site
package or put the configuration in your ``config/system/additional.php``.


.. _configuration-gitlab:

Using the GitLab provider included in this extension
----------------------------------------------------

Configuring the GitLab login provider is pretty straightforward. Just put the following configuration into your
``ext_localconf.php`` or the aforementioned ``config/system/additional.php`` and customize it to your needs.

.. code-block:: php

   \Mfc\OAuth2\ResourceServer\Registry::addServer(
       'gitlab', // identifier for the Resource Server
       'Login with GitLab', // Text displayed on the Login Screen
       \Mfc\OAuth2\ResourceServer\GitLab::class,
       [
           'enabled'   => true, // Enable/Disable the provider
           'arguments' => [
               'appId'                => 'your-app-id',
               'appSecret'            => 'your-app-secret',
               'gitlabServer'         => 'https://gitlab.com', // Your GitLab Server
               'gitlabAdminUserLevel' => \Mfc\OAuth2\ResourceServer\GitLab::USER_LEVEL_DEVELOPER, // User level at which the user will be given admin permissions
               'gitlabDefaultGroups'  => '0', // Groups to assign to the User (comma separated list possible)
               'gitlabUserOption'     => 0, // UserConfig
               'blockExternalUser'    => false, // Blocks users with flag external from access the backend
               'projectName'          => 'your/repo', // the repository from which user information is fetched
           ],
       ]
   );

You can obtain the required information for the provider by going to either
https://gitlab.com/profile/applications if you're using the hosted version of GitLab,
or to the equivalent page on your self-hosted GitLab server.

When creating the application within GitLab, you might need the following information:

* Redirect URI: ``<your-domain-here>/typo3/index.php``, plus ``<your-domain-here>/typo3/oauth2/identity/callback``
  if users shall link their accounts themselves (:ref:`identities-redirect-uri`)
* Scopes: ``api``, ``read_user``, ``openid``


.. _configuration-display-name:

Naming a provider in the backend
--------------------------------

The text given as second argument of ``Registry::addServer()`` is shown on the **login screen** (for example
*Login with GitLab*). Wherever the provider is shown **inside the backend** (user settings, the page for linking
accounts), its *display name* is used. Set it with the optional ``displayName`` option:

.. code-block:: php

   \Mfc\OAuth2\ResourceServer\Registry::addServer(
       'sso',
       'Login with SSO',
       \Mfc\OAuth2\ResourceServer\Keycloak::class,
       [
           'enabled' => true,
           'displayName' => 'Company SSO', // optional
           'arguments' => [ /* ... */ ],
       ]
   );

Without ``displayName`` the generic name of the implementation is used (*GitLab*, *Keycloak*). Custom resource servers
that extend ``AbstractResourceServer`` can override the static method ``getDefaultDisplayName()``, otherwise
the class name is used. Implementations that do not extend it fall back to the login screen text. Existing
registrations keep working unchanged.


.. _configuration-custom-provider:

Creating your own provider
--------------------------

To create your own provider, you need to create your own extension, and create a class which extends
``Mfc\OAuth2\ResourceServer\AbstractResourceServer``. You can then use the same boilerplate shown in
:ref:`configuration-gitlab` to register your newly created provider. The ``arguments`` array included in the
provider registration will be provided as-is as the first argument to your provider's constructor, with the
addition of a ``providerName`` key which contains the identifier you set in your registration.

**Example**

You've created your own extension, and created the class ``Just\AnExample\Providers\ExampleProvider``.
To register your provider you'd extend the configuration as follows:

.. code-block:: php

   \Mfc\OAuth2\ResourceServer\Registry::addServer(
       'example-provider', // identifier for the Resource Server
       'Login with Example', // Text displayed on the Login Screen
       \Just\AnExample\Providers\ExampleProvider::class,
       [
           'enabled'   => true, // Enable/Disable the provider
           'arguments' => [
               'yourarg' => 'somevalue',
               // ...
           ],
       ]
   );

The first argument passed to your provider will be:

.. code-block:: php

   [
       'providerName' => 'example-provider',
       'yourarg' => 'somevalue',
       // ...
   ];


.. _configuration-behaviour-change:

Behaviour change: linking of existing backend users and Keycloak administrators
-------------------------------------------------------------------------------

Since version 4.4.1 the extension no longer trusts the username or e-mail address supplied by the OAuth provider
as proof of identity. Depending on your setup you need to adapt your configuration.

**Existing backend users are not linked automatically anymore**

Previously, the first login of an OAuth account linked it to an existing backend user with the same username or
e-mail address. Many providers let their users choose or change these values, so this allowed taking over
existing accounts. Now:

* A user is only logged in if the backend user is linked to exactly the OAuth account that signed in.
* Existing backend users are only linked by username or e-mail address if the extension setting
  ``linkExistingUsers`` is enabled (disabled by default). **This setting is deprecated**, see
  :ref:`identities-deprecation`: let users link their accounts themselves instead (:ref:`identities-linking`).
* A backend user that is already linked to another OAuth account is never linked again.
* Empty usernames and e-mail addresses never match an existing user.
* Refused logins are logged as warnings.

Users that were linked before the update are not affected. Check ``be_users.oauth_identifier`` (before running the
upgrade wizard, see :ref:`identities-update`) or the table ``tx_oauth2_identities`` for accounts that existed before
OAuth was enabled: an identity there means the account was linked by username or e-mail address.

**Keycloak: administrators require an** ``isAdmin`` **callable**

The Keycloak provider used to create every user as backend administrator unless an ``isAdmin`` callable was
configured. Now nobody is administrator without it. The callable receives the groups of the Keycloak user and
returns whether the user is an administrator:

.. code-block:: php

   'isAdmin' => static fn(array $groups): bool => in_array('typo3-admins', $groups, true),

.. warning::

   If ``overrideUser`` is enabled, the administrator flag is rewritten on every login. Keycloak users that
   are administrators only because of the former default lose their administrator rights at their next login.
   Configure ``isAdmin`` before updating.

**Disabled resource servers cannot be used for logins**

A resource server registered with ``'enabled' => false`` (or without the ``enabled`` option, which defaults to
``false``) used to be hidden on the login screen only. Logging in with it by calling the login URL directly still
worked. Now such logins are refused. Servers you rely on must be registered with ``'enabled' => true``.

**"Enable Backend Login" now switches the OAuth2 login off as a whole**

The extension setting ``enableBackendLogin`` used to decide only whether the OAuth2 button is shown on the login
screen. A login started by calling the login URL directly (for example from a bookmark) still redirected to the
provider and logged the user in, although the setting was off. Now the login follows the setting, so the button and
the login always agree:

* With the setting off, nobody can start an OAuth2 login: the login URL does not redirect to the provider anymore.
* The setting is evaluated on every login request. If you switch it off while a user is at the provider, that login is
  refused when the provider sends the user back: nobody is logged in and no backend user is created.
* An empty or missing value counts as off, like it does for the button.
* Refused logins are logged at info level.

If you use the OAuth2 login through your own login link while ``enableBackendLogin`` is off, enable the setting.
The setting only concerns logging in. Backend users who are already logged in can still link and unlink their
identities (:ref:`identities-linking`), and the ``'enabled'`` option of a single resource server works as before.
