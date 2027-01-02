<?php

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Use the matching WordPress test library and core from composer.lock.
$tests_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';

if ( ! file_exists( $tests_dir . '/includes/bootstrap.php' ) ) {
	throw new RuntimeException( 'Install the Composer development dependencies before running PHPUnit.' );
}

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );

require_once $tests_dir . '/includes/functions.php';

function load_webauthn_test_plugins(): void {
	require_once dirname( __DIR__ ) . '/vendor/wordpress/two-factor/two-factor.php';
	require_once dirname( __DIR__ ) . '/index.php';
}

tests_add_filter( 'muplugins_loaded', 'load_webauthn_test_plugins' );

// The core test runner creates its own WordPress database tables.
require $tests_dir . '/includes/bootstrap.php';
