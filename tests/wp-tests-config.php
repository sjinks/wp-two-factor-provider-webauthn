<?php

// The WordPress test library creates and drops tables. Require an explicitly
// configured disposable database; do not inherit a normal WordPress config.
$db_name     = getenv( 'WP_TEST_DB_NAME' );
$db_user     = getenv( 'WP_TEST_DB_USER' );
$db_password = getenv( 'WP_TEST_DB_PASSWORD' );
$db_host     = getenv( 'WP_TEST_DB_HOST' );

if ( 'cli' !== PHP_SAPI
	|| false === $db_name || ! preg_match( '/\A[a-zA-Z0-9_]+_tests?\z/', $db_name )
	|| false === $db_user || '' === $db_user
	|| false === $db_password
	|| false === $db_host || '' === $db_host ) {
	throw new RuntimeException( 'Set WP_TEST_DB_NAME (ending in _test or _tests), WP_TEST_DB_USER, WP_TEST_DB_PASSWORD and WP_TEST_DB_HOST for a dedicated test database.' );
}

define( 'ABSPATH', dirname( __DIR__ ) . '/vendor/johnpbloch/wordpress-core/' );
define( 'DB_NAME', $db_name );
define( 'DB_USER', $db_user );
define( 'DB_PASSWORD', $db_password );
define( 'DB_HOST', $db_host );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required by the WordPress test library.

define( 'WP_TESTS_DOMAIN', 'webauthn-tests.invalid' );
define( 'WP_TESTS_EMAIL', 'admin@example.test' );
define( 'WP_TESTS_TITLE', 'WebAuthn PHPUnit test site' );
define( 'WP_PHP_BINARY', escapeshellarg( PHP_BINARY ) );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );
define( 'WP_DEBUG', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
