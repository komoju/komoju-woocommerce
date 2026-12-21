# Testing KOMOJU for WooCommerce

There are Cypress end-to-end tests, standalone PHP tests under `tests/php/`,
and React component tests under `tests/js/`.

## PHP tests

These stub the WordPress/WooCommerce functions they need, so they run without
Docker, a database, or API keys:

```bash
php tests/php/fields-session-total-test.php
php tests/php/blocks-translation-test.php
php tests/php/ipn-async-completion-test.php
php tests/php/ipn-cancellation-test.php
php tests/php/ipn-validation-test.php
php tests/php/settings-credentials-test.php
```

Each file is self-contained and exits non-zero on failure. CI runs every
`tests/php/*-test.php` (see `.github/workflows/lint.yml`).

The completion regression covers background completion before IPN handler
initialization, duplicate jobs, paid/refunded orders, fresh
state after lock acquisition, the authorized/captured event pair, webhook lock
contention, deferred workers, database errors, exception-safe lock release, and
unchanged processing for unknown adapters (including MySQL-emulating drivers).
Serialization is enabled only for the core `wpdb` class with `is_mysql === true`;
custom drivers, even MySQL-backed ones, keep the original paths. These stubs do
not prove database locking. Changes also need concurrent MySQL/MariaDB requests
with HPOS and legacy storage, plus adapter checks that no locking SQL is issued.

## Checkout component tests

These run the shipped Blocks integration with real React hooks and stub only
WooCommerce, network, and Fields boundaries. They cover amount/currency changes,
Fields remounting, stale refresh responses, and changes during authentication.
They do not replace browser/3DS tests.

```bash
cd tests
CYPRESS_INSTALL_BINARY=0 npm ci
node --test js/*.test.cjs
```

## End-to-end tests

The end-to-end tests use [cypress](https://cypress.io).

The shared setup loads KOMOJU Fields from
`https://multipay.staging.komoju-dev.com/fields.js`.

Webhook fixtures sign the exact request body with a test secret; development environments use the same signature validation as other installations.

The webhook specs use CLI-only fixtures in a disposable WordPress container with `WP_ENVIRONMENT_TYPE=local`. Set `CYPRESS_WORDPRESS_CONTAINER` to that container's name; fixtures change plugin settings and create test orders. From `tests/`, run:

```bash
CYPRESS_WORDPRESS_CONTAINER=wordpress-test npx cypress run --spec 'cypress/e2e/*webhook*.cy.js'
```

Use `--config baseUrl=http://localhost:8010` if the disposable site is not on the default port.

These tests should work on a fresh `docker-compose up`. If your database is not fresh, you can clear it with the following commands:

```bash
# delete dev containers and database
docker-compose down --volumes
```


To run tests,

```bash
npx cypress run
```


To visually debug and inspect the in-progress tests,

```bash
npx cypress open
```
