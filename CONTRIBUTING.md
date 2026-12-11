# Contributing

SOPNavi is a TYPO3 application; the site package is in `packages/sopnavi/`.
Follow existing project and TYPO3 patterns, keep changes focused, and update
affected documentation and tests. User-facing text uses Swiss Standard German
(de-CH). Do not add clinical guidance; demonstration content must remain
explicitly non-clinical.

## Local development

Install DDEV and its container runtime, then run:

```sh
ddev start
ddev composer install
```

DDEV uses PHP 8.5, Apache, MariaDB 11.8 and `pdftotext`; the site URL is
`https://sopnavi.ddev.site/`. When replacing previously published asset links,
run `ddev exec php scripts/prepare-assets.php` before `ddev composer install`.

The DDEV TYPO3 configuration connects to the `sopnavi` database, not DDEV's
default `db` database. For a new local database, create it and grant access:

```sh
ddev mysql -e "CREATE DATABASE sopnavi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON sopnavi.* TO 'db'@'%';"
```

For a fresh installation, use TYPO3's installer and follow the
[site configuration and fresh-site provisioning](README.md#site-configuration)
instructions, prefixing TYPO3 commands with `ddev exec`.

Import production data only with explicit authorization and appropriate
safeguards. Target `sopnavi`, restrict local access and disable external
integrations: imported databases may contain real accounts, secrets or
integration settings. When importing files, point private storage to
`/var/www/html/private/documents/` locally. Follow the deployment and data
protection guidance in the README.

## Validation

After installing dependencies, run the checks relevant to your changes:

```sh
ddev exec php packages/sopnavi/Tests/extraction.php
ddev exec php packages/sopnavi/Tests/site-configuration.php
ddev exec vendor/bin/typo3 fluid:analyze
ddev exec vendor/bin/typo3 site:validate
```

`site:validate` requires a configured local TYPO3 site. For dependency changes,
also run `ddev composer validate --no-check-publish`.

### Integration suite

Run the end-to-end integration suite in the existing DDEV project:

```sh
ddev exec php packages/sopnavi/Tests/integration.php
```

The runner uses the existing code and dependencies, automatically creating a
temporary SQLite database, configuration and file storage with synthetic
fixtures. It starts a PHP server on a temporary loopback port and
removes the test directory and stops the server on completion or failure.
It does not use the normal DDEV database, site configuration, uploaded files
or real recipients. Test emails are sent to DDEV Mailpit, where they remain
available for inspection (`ddev mailpit`); the suite does not delete mail.
Mailpit's configured retention limits still apply. An abrupt termination may
leave temporary files behind.

## Submitting changes

Describe the change and its impact, and report the checks run and any that
could not be run. Use synthetic, non-confidential examples and fixtures.
