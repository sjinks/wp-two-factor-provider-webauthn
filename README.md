# WebAuthn Provider for Two Factor Plugin

[![Build and Test](https://github.com/sjinks/wp-two-factor-provider-webauthn/actions/workflows/ci.yml/badge.svg)](https://github.com/sjinks/wp-two-factor-provider-webauthn/actions/workflows/ci.yml)
[![Code Standards Compliance Checks](https://github.com/sjinks/wp-two-factor-provider-webauthn/actions/workflows/lint.yml/badge.svg)](https://github.com/sjinks/wp-two-factor-provider-webauthn/actions/workflows/lint.yml)
[![Static Code Analysis](https://github.com/sjinks/wp-two-factor-provider-webauthn/actions/workflows/static-code-analysis.yml/badge.svg)](https://github.com/sjinks/wp-two-factor-provider-webauthn/actions/workflows/static-code-analysis.yml)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=sjinks_wp-two-factor-provider-webauthn&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=sjinks_wp-two-factor-provider-webauthn)
[![CodeQL Analysis](https://github.com/sjinks/wp-two-factor-provider-webauthn/actions/workflows/codeql-analysis.yml/badge.svg)](https://github.com/sjinks/wp-two-factor-provider-webauthn/actions/workflows/codeql-analysis.yml)
[![Donate](https://img.shields.io/badge/Donate-PayPal-green.svg)](https://www.paypal.com/donate/?hosted_button_id=SAG6877JDJ3KU)

This plugin adds WebAuthn and passkey support to the [Two Factor](https://wordpress.org/plugins/two-factor/) plugin, providing a modern, secure authentication method.

**Features:**

* Support for WebAuthn and passkeys (Windows Hello, Touch ID, YubiKeys, etc.)
* Backward compatibility with previously registered U2F security keys
* User-friendly settings and seamless authentication experience
* Customizable error logging and behavior via action hooks
* Works with the Two Factor plugin for flexible 2FA authentication

The plugin enables users to register and use hardware security keys and platform authenticators for stronger protection against password-based attacks and phishing.

Google Chrome [deprecated the U2F API](https://groups.google.com/a/chromium.org/g/blink-dev/c/xHC3AtU_65A/m/yg20tsVFBAAJ). As a consequence, the U2F provider of the Two Factor plugin no longer works. This plugin uses the WebAuthn Authentication API compatible with U2F and provides a replacement for the U2F provider.

The integration is seamless: if the user has U2F credentials registered, the plugin will import them. If the user has the U2F provider enabled, the plugin will automatically enable the WebAuthn provider as well. If the U2F provider is set as the primary authentication method, it will be replaced with WebAuthn, keeping U2F as a backup method.

https://user-images.githubusercontent.com/7810770/150708968-3c331612-54ad-4373-9d36-6ec064301755.mp4

See [readme.txt](readme.txt) for the changelog.

## Read-only credential registration status

Trusted PHP integrations (for example, an administrator's audit report) can
feature-detect the provider's `has_registered_credential( WP_User $user ): ?bool`
method on the provider instance returned by Two Factor:

```php
$providers = Two_Factor_Core::get_supported_providers_for_user( $user );
$provider  = $providers['TwoFactor_Provider_WebAuthn'] ?? null;
$status    = null;

if ( $provider instanceof TwoFactor_Provider_WebAuthn && is_callable( [ $provider, 'has_registered_credential' ] ) ) {
    $status = $provider->has_registered_credential( $user );
}
```

The result is tri-state:

* `true`: at least one stored modern credential record is associated with the
  specified existing WordPress user ID, including a U2F key that was already migrated.
* `false`: the account exists but neither a modern record nor an exact legacy
  U2F metadata key was found.
* `null`: status is unknown. This includes legacy-only metadata (even malformed
  or empty metadata, since its migration outcome is not known), an invalid
  or deleted user, an unavailable schema, or a query failure when the database
  layer returns control. WordPress can terminate a request during a fatal
  database outage; this API does not override that behavior.

The API selects only a scalar, not credential values, handles, or key material.
It does not create a handle, migrate U2F keys, update credentials or settings,
or change the existing provider availability/authentication behavior.
The lookup applies to the network-shared credential store keyed by WordPress
user ID on multisite. The caller must authorize access to this target user's
status; no HTTP endpoint is added.

This is a point-in-time registration check, not proof that an authenticator is
usable for a login, that the provider is enabled, or that MFA is enforced.
Use Two Factor's separate supported/enabled-provider APIs for those settings.
A legacy-only user remains unknown until the existing authentication or
management flow migrates the keys; do not call the migration-capable
`is_available_for_user()` just to turn unknown into a positive audit result.

The native PHPUnit integration suite below covers the registration status
contract, including legacy and revoked credentials, database errors,
multisite scope, and the absence of writes. Run the credential status tests
with `vendor/bin/phpunit --filter Test_Credential_Status`.


## PHPUnit integration tests

The PHPUnit suite uses the WordPress test library, core and Two Factor plugin
already pinned in `composer.lock`. Install Composer development dependencies:

```sh
composer install
```

Create a dedicated empty MySQL/MariaDB database and a user with permissions
on **that database only**. The test runner creates and drops WordPress test
tables; do not point it at a development or production database containing
data you want to keep. The database name must end in `_test` or `_tests`.

Configure the test connection explicitly (replace the example credentials
with those for your disposable database):

```sh
export WP_TEST_DB_NAME=wordpress_test
export WP_TEST_DB_USER=wordpress
export WP_TEST_DB_PASSWORD=wordpress
export WP_TEST_DB_HOST=127.0.0.1:3306
composer test
WP_MULTISITE=1 composer test
```

Use `vendor/bin/phpunit --filter <test-name>` to run selected tests.
The native PHP CI matrix runs both single-site and multisite against an
isolated MariaDB service, with the WordPress versions locked by Composer.
The separate existing browser E2E matrix remains unchanged.

## Copilot Customizations

This repository includes workspace Copilot customizations (instructions, prompts, agents, and hooks).

See [CUSTOMIZATIONS.md](.github/CUSTOMIZATIONS.md) for usage and invocation examples.
