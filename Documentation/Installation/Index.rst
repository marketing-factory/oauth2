.. include:: ../Includes.txt

.. _installation:


Installation
============

The only way to install this extension is by using `Composer <https://getcomposer.org/>`__.
In your Composer based TYPO3 project root, just run:

.. code-block:: bash

   composer require mfc/oauth2

The extension does not require a specific HTTP client. The GitLab API client picks up whichever PSR-18 client is
installed in your project through `php-http/discovery <https://docs.php-http.org/en/latest/discovery.html>`__.

Afterwards update the database schema and run the upgrade wizard ``mfcOauth2MigrateIdentifiers``, see
:ref:`identities-update`. This is required when you update from version 4.x, otherwise nobody can log in with OAuth2.
