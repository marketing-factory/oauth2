.. include:: ../Includes.txt

.. _identities:


Multiple OAuth2 identities per user
===================================

A backend user can have **several** OAuth2 identities. Each of them can be used to log in as that user. An identity is
the combination of a registered resource server and the account's ID at the provider (for example
``keycloak|1b2c3d4e-…``), the same value the extension has always used to recognise an account.

This allows to

* switch to another identity provider without losing the existing backend users (:ref:`identities-migration`),
* let users link their account themselves, instead of relying on the username or e-mail address
  (:ref:`identities-linking`).

The identities are stored in the table ``tx_oauth2_identities``. A database unique index guarantees that an
identity belongs to exactly one backend user.


.. _identities-update:

Updating from a version with one identity per user
--------------------------------------------------

Earlier versions stored the identity in the column ``be_users.oauth_identifier``. After updating:

1. Update the database schema (*Admin Tools > Maintenance > Analyze Database Structure*, or
   ``vendor/bin/typo3 database:updateschema``).
2. Run the upgrade wizard (*Admin Tools > Upgrade > Upgrade Wizard*, or
   ``vendor/bin/typo3 upgrade:run mfcOauth2MigrateIdentifiers``). It copies every identifier of a not deleted
   backend user into ``tx_oauth2_identities``.

The wizard is safe to run more than once and does not change or remove ``be_users.oauth_identifier``. The column is
**no longer read or written** by the extension, it only remains so that you can roll back. It will be removed in a
later major version.

.. warning::

   Until the wizard has run, **nobody can log in with OAuth2**, because the extension only looks at the new table.
   Run it as part of your deployment.

If several backend users carry the same identifier (the old schema did not prevent this), only the user with the
lowest uid keeps it. The others are not migrated and reported in the log; decide yourself which user is the right one
and let that user link the account again. Identifiers are compared case sensitively.


.. _identities-linking:

Linking an account
------------------

Every backend user can link additional accounts to their own user:

1. Open *User Settings > Account security*. The entry *OAuth2 identities* lists the linked accounts.

   .. figure:: ../Images/user-settings.png
      :alt: The OAuth2 identities entry in the user settings
      :class: with-border

      The user settings show the linked accounts and lead to the management page.

2. Choose *Manage linked accounts*. The page lists the linked accounts and offers a button for each enabled
   resource server.

   .. figure:: ../Images/identities-module.png
      :alt: The page for linking and unlinking accounts
      :class: with-border

      Linking and unlinking happens on this page.

3. Choose *Link account at …*. You are sent to the provider and log in there. Afterwards you are back in TYPO3
   and the account is listed.

From then on you can log in with either account, and the **same backend user** is used.

Linking only ever adds an identity to **your own, currently logged-in** user. The provider has to confirm that you
control the account. There is no way to link an account for another user.

An account is refused if

* it is already linked to a backend user. This includes your own user, and it also applies if the account has
  automatically created a second backend user earlier. Accounts are never moved from one user to another. The other
  user has to be removed first (see :ref:`identities-administrators`),
* the provider reports the account as inactive,
* the maximum number of accounts per user is reached (``maxIdentitiesPerUser``, default 5),
* a listener of ``IdentityLinking`` vetoes it (see :ref:`identities-events`).

Refusals do not tell you *why* an account is in use, to not expose who owns it. The reason is written to the log.

.. figure:: ../Images/rejected-callback.png
   :alt: Error message after a rejected callback
   :class: with-border

   A callback that does not belong to a link that this session started is rejected.

.. important::

   Linking and unlinking is only possible within a short time after logging in
   (``identityChangeMaxSessionAge``, default 15 minutes). If your login is older, log out and in again. This keeps a
   forgotten or stolen session from adding a login method for somebody else.


.. _identities-unlinking:

Unlinking an account
--------------------

*Unlink* removes an account from your user. It can no longer be used to log in, and it can be linked again, also by
somebody else.

The **last remaining** account cannot be unlinked, because users created through OAuth2 have no usable password and
would lock themselves out. Linking and unlinking are separate steps by design; there is no "move".


.. _identities-sessions:

Sessions and removed identities
-------------------------------

At login the extension records **which identity** authenticated the backend session, in the server-side session
record (the browser cannot change it). The page for managing accounts marks the identity that was used for the
current login. Logins with a password have no identity.

When an identity is removed, the sessions that were created with it **end**. This applies to

* unlinking by the user,
* deleting the identity as administrator, and
* deleting the backend user.

This matters if an account at the provider was compromised: unlinking or deleting the identity also logs out whoever
is still signed in through it. Sessions of the user's other identities and password logins stay. Sessions of which the
origin is unknown, because they were created before the extension recorded it, are ended as well. The session in
which a user removes **their own** identity is kept, so the user is not logged out in the middle of the action.

.. note::

   The recorded identity is for display, audit and revoking only. Whether an identity is valid is always decided by
   the table ``tx_oauth2_identities``, never by the session.


.. _identities-migration:

Switching to another identity provider
--------------------------------------

To move your users to a different provider (or a different realm), without creating duplicate backend users:

1. Register the new provider as an additional resource server (see :ref:`configuration`) and keep the old one
   enabled for now.
2. Register the new redirect URI at the new provider (see :ref:`identities-redirect-uri`).
3. Every user logs in with the old account, opens *User Settings > Account security > Manage linked accounts* and
   links the account at the new provider.
4. As soon as all users have linked their new account, disable the old resource server. Users can unlink the old
   account if they want to.

.. note::

   Do not let users simply log in with the new provider: that would create a **new** backend user, with none of the
   permissions and settings of the existing one. Link first.

Both accounts can be used in parallel for as long as the old server stays registered. The identity of a disabled
server stays stored, but cannot be used for logins.


.. _identities-redirect-uri:

Redirect URI at the provider
----------------------------

Linking uses a different callback than logging in, because the user is already logged in and the callback must be
bound to that session. Register this **additional** redirect URI for each OAuth2 client at the provider:

.. code-block:: text

   https://<your-domain>/typo3/oauth2/identity/callback

Use your backend entry point if you changed it (``$GLOBALS['TYPO3_CONF_VARS']['BE']['entryPoint']``). The URI is the
same for all resource servers. The existing login redirect URI stays as it is.

A custom resource server that extends ``AbstractResourceServer`` is supported out of the box. If it overrides the
constructor, it must set ``$this->linkMode = (bool)($arguments['linkMode'] ?? false);`` before it builds its redirect
URI (see ``Keycloak`` for an example).


.. _identities-administrators:

For administrators
------------------

The identities of a user are shown in the backend user record, on the tab *Extended*.

.. figure:: ../Images/be-user-record.png
   :alt: Linked OAuth2 identities in the backend user record
   :class: with-border

   Administrators can see and delete identities, but not add or change them.

* Administrators can **delete** identities, for example if an employee's account at the provider was compromised or
  a duplicate user has to be freed up. Deleting happens through DataHandler and is therefore recorded in the
  backend log and the record history.
* Administrators can **not** create, edit, copy or move identities, neither in the form nor through the
  DataHandler API. An identity is only valid if the account holder proved control over it through the provider.
  This is enforced by a DataHandler hook, not only by the form.
* Deleting a backend user deletes its identities.
* Every refused change and every link or unlink is logged by the PSR-3 logger of the extension
  (channel ``Mfc.OAuth2…``). Configure a log writer for it in ``$GLOBALS['TYPO3_CONF_VARS']['LOG']['Mfc']['OAuth2']``
  to keep the entries.

Extension settings
~~~~~~~~~~~~~~~~~~

``maxIdentitiesPerUser``
   Maximum number of identities per backend user. Default ``5``.

``identityChangeMaxSessionAge``
   Number of seconds after the login in which accounts can be linked or unlinked. Default ``900``.


.. _identities-events:

PSR-14 events
-------------

``Mfc\OAuth2\Event\IdentityLinking``
   Dispatched before an identity is linked, after the provider confirmed the account. Call ``deny()`` to veto the
   link. Provides the resource owner, the user record, the provider name and the identifier.

``Mfc\OAuth2\Event\IdentityLinked`` and ``Mfc\OAuth2\Event\IdentityUnlinked``
   Dispatched after an identity was linked or unlinked. Provide the uid of the backend user, the provider name and
   the identifier.

``UserLoginAttempted`` and ``UserProfileUpdated`` are unchanged, except that the user record no longer contains
a meaningful ``oauth_identifier`` (see :ref:`identities-breaking`).


.. _identities-security:

Security considerations
-----------------------

* **One owner per identity.** Enforced by a unique database index with binary collation, so identifiers that only
  differ in case are different accounts. The comparison is repeated in PHP.
* **Login resolves the user through the identity**, then requires that the identity belongs to exactly this user and
  the provider reports the account as active. Deleted and disabled users cannot log in.
* **Linking is bound to the session.** The ``state`` is a random value stored in the server-side session of the
  user who started the link. It is single use, expires after 10 minutes, and is checked against the user. A
  callback with a state from elsewhere (an attacker who lures a logged-in user to a prepared callback URL) cannot
  link anything. The callback route is deliberately *not* protected by the backend request token, because the
  provider cannot carry one.
* **No linking by username or e-mail address.** See :ref:`identities-deprecation`.
* **Recently logged in.** Linking and unlinking require a session created by a login within the configured time.
* **Removing an identity ends its sessions.** See :ref:`identities-sessions`.
* **Last identity** cannot be removed by the user, a limit of identities per user applies.
* **Nothing is moved.** Linking an account that belongs to anybody else is refused, so an account cannot be taken
  over by "stealing" its identity.
* **No write path besides the OAuth round trip.** See :ref:`identities-administrators`.

Please report vulnerabilities as described in ``SECURITY.md``.


.. _identities-deprecation:

Deprecation: ``linkExistingUsers``
----------------------------------

The extension setting ``linkExistingUsers`` links a user to the first OAuth account whose username or e-mail address
matches. This is **deprecated and will be removed**. Both values are chosen by the account holder at most
providers, so enabling it lets such an account take over an existing user, including administrators.

Use the self-service linking described above instead. If you currently rely on ``linkExistingUsers`` to connect
existing users, ask them to link their account (or link it yourself while you are logged in as that user). A warning
is logged every time the setting links a user.


.. _identities-breaking:

Changes that may affect your code
---------------------------------

* ``be_users.oauth_identifier`` is no longer read or written. Use
  ``Mfc\OAuth2\Domain\IdentityRepository`` (``findByIdentifier()``, ``findByUser()``).
* The user record passed to ``UserProfileUpdated`` and ``UserLoginAttempted`` has no up-to-date ``oauth_identifier``
  any more. Listeners that need the identifier can ask the resource server with
  ``getOAuthIdentifier($event->resourceOwner)``.
* ``OAuth2LoginService`` gets the ``IdentityRepository`` and the ``LoginIdentityTracker`` as additional constructor
  arguments.
* ``ResourceServerInterface::getAuthorizationUrl()`` may return ``null`` as nonce cookie (link mode).
* ``Registry::getResourceServerInstance()`` has an optional second argument ``$linkMode``.
* ``AbstractResourceServer`` has a public ``getProviderName()``. Subclasses must not declare their own private
  ``$providerName`` any more.
