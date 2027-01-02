<?php

use WildWolf\WordPress\TwoFactorWebAuthn\Plugin;
use WildWolf\WordPress\TwoFactorWebAuthn\Schema;
use WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_User;

/**
 * @covers \WildWolf\WordPress\TwoFactorWebAuthn\Plugin
 * @covers \WildWolf\WordPress\TwoFactorWebAuthn\Schema
 * @uses \WildWolf\WordPress\TwoFactorWebAuthn\Settings
 * @uses \WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_Provider
 */
class Test_Plugin extends WP_UnitTestCase /* NOSONAR */ {
	public function test_schema_and_provider_are_loaded(): void {
		self::assertSame( Schema::LATEST_VERSION, (int) get_site_option( Schema::VERSION_KEY ) );
		self::assertTrue( Schema::instance()->is_installed() );
		self::assertFalse( Schema::instance()->is_update_needed() );
		self::assertSame( 9, has_action( 'init', [ Plugin::instance(), 'init' ] ) );
		self::assertInstanceOf( TwoFactor_Provider_WebAuthn::class, Two_Factor_Core::get_providers()[ TwoFactor_Provider_WebAuthn::class ] );
	}

	/**
	 * @covers \WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_User
	 */
	public function test_user_handle_can_be_created_and_read_from_database(): void {
		$user = self::factory()->user->create_and_get();
		$sut  = WebAuthn_User::get_for( $user );

		self::assertNull( $sut->get_user_handle_if_exists() );
		$handle = $sut->getUserHandle();

		// Force the second lookup through the installed database schema.
		wp_cache_delete( sprintf( 'handle:%u', $user->ID ), WebAuthn_User::CACHE_GROUP_NAME );
		self::assertSame( $handle->toString(), $sut->get_user_handle_if_exists()?->toString() );
	}
}
