<?php

use WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_Credential_Store;
use WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_User;
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\Crypto\CoseKey;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only synthetic rows and state snapshots.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names supplied by the plugin's test schema.

/**
 * @covers \WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_Provider
 * @covers \WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_Credential_Store
 * @uses \WildWolf\WordPress\TwoFactorWebAuthn\Credential_Migrator
 * @uses \WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_User
 */
class Test_Credential_Status extends WP_UnitTestCase /* NOSONAR */ {
	private function provider(): TwoFactor_Provider_WebAuthn {
		return TwoFactor_Provider_WebAuthn::get_instance();
	}

	private function new_user(): WP_User {
		return self::factory()->user->create_and_get();
	}

	private function insert_modern_credential( WP_User $user ): string {
		global $wpdb;

		$handle     = WebAuthn_User::get_for( $user )->getUserHandle()->toString();
		$credential = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		$inserted   = $wpdb->insert(
			$wpdb->webauthn_credentials,
			[
				'user_handle'   => $handle,
				'credential_id' => $credential,
				'public_key'    => 'synthetic-record-not-for-login',
				'counter'       => 0,
				'name'          => 'Fixture',
				'added'         => 1,
				'last_used'     => 1,
				'u2f'           => 0,
			]
		);
		self::assertSame( 1, $inserted );

		return $credential;
	}

	/** @return array<string, mixed> */
	private function legacy_key(): array {
		// The public P-256 generator point is synthetic test data, never an authenticator's private key.
		$point = hex2bin(
			'046b17d1f2e12c4247f8bce6e563a440f277037d812deb33a0f4a13945d898c296'
			. '4fe342e2fe1a7f9b8ee7eb4a7c0f9e162bce33576b315ececbb6406837bf51f5'
		);
		self::assertIsString( $point );

		return [
			'keyHandle'   => rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ),
			'publicKey'   => rtrim( strtr( base64_encode( $point ), '+/', '-_' ), '=' ),
			'certificate' => 'synthetic-certificate',
			'counter'     => 0,
			'name'        => 'Legacy fixture',
			'added'       => 1,
			'last_used'   => 1,
		];
	}

	private function snapshot( WP_User ...$users ): string {
		global $wpdb;
		$state = [];

		foreach ( $users as $user ) {
			$state[] = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->webauthn_users} WHERE user_id = %d", $user->ID ) );
			$state[] = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT credentials.* FROM {$wpdb->webauthn_credentials} AS credentials
					INNER JOIN {$wpdb->webauthn_users} AS users ON users.user_handle = credentials.user_handle
					WHERE users.user_id = %d ORDER BY credentials.id",
					$user->ID
				)
			);
			$state[] = get_user_meta( $user->ID, WebAuthn_Credential_Store::REGISTERED_KEY_LEGACY_META, false );
			$state[] = get_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true );
		}
		$state[] = get_option( '2fa_webauthn_settings' );

		return hash( 'sha256', wp_json_encode( $state, JSON_THROW_ON_ERROR ) );
	}

	public function test_no_registration_and_invalid_user(): void {
		$user   = $this->new_user();
		$before = $this->snapshot( $user );

		self::assertFalse( $this->provider()->has_registered_credential( $user ) );
		self::assertNull( $this->provider()->has_registered_credential( new WP_User() ) );
		self::assertSame( $before, $this->snapshot( $user ), 'no handle or credential is created' );
	}

	/** @dataProvider deleted_account_cases */
	public function test_retained_user_object_for_deleted_account_is_unknown( bool $registered ): void {
		$user = $this->new_user();
		if ( $registered ) {
			$this->insert_modern_credential( $user );
		}

		self::assertSame( $registered, $this->provider()->has_registered_credential( $user ) );
		self::assertTrue( self::delete_user( $user->ID ) );
		self::assertTrue( $user->exists(), 'The retained object still has an ID.' );
		self::assertNull( $this->provider()->has_registered_credential( $user ) );
	}

	/** @return array<string, array{bool}> */
	public function deleted_account_cases(): array {
		return [
			'no registration'     => [ false ],
			'modern registration' => [ true ],
		];
	}

	public function test_modern_registration_and_wrong_user_cache(): void {
		$owner = $this->new_user();
		$other = $this->new_user();
		$this->insert_modern_credential( $owner );
		$before = $this->snapshot( $owner, $other );

		$owner_cache_key = sprintf( 'handle:%u', $owner->ID );
		wp_cache_delete( $owner_cache_key, WebAuthn_User::CACHE_GROUP_NAME );
		self::assertFalse( wp_cache_get( $owner_cache_key, WebAuthn_User::CACHE_GROUP_NAME ) );
		self::assertTrue( $this->provider()->has_registered_credential( $owner ) );
		self::assertFalse( wp_cache_get( $owner_cache_key, WebAuthn_User::CACHE_GROUP_NAME ), 'status must not populate the handle cache' );
		self::assertFalse( $this->provider()->has_registered_credential( $other ) );

		// A stale cache mapping for someone else must not grant registration status.
		$handle = WebAuthn_User::get_for( $owner )->getUserHandle()->toString();
		$key    = sprintf( 'handle:%u', $other->ID );
		wp_cache_set( $key, $handle, WebAuthn_User::CACHE_GROUP_NAME, 3600 );
		try {
			self::assertFalse( $this->provider()->has_registered_credential( $other ) );
			self::assertSame( $handle, wp_cache_get( $key, WebAuthn_User::CACHE_GROUP_NAME ) );
		} finally {
			wp_cache_delete( $key, WebAuthn_User::CACHE_GROUP_NAME );
		}
		self::assertSame( $before, $this->snapshot( $owner, $other ) );
	}

	/**
	 * @dataProvider legacy_metadata_cases
	 */
	public function test_legacy_only_registration_is_unknown_and_unchanged( string $kind ): void {
		$user = $this->new_user();
		$data = match ( $kind ) {
			'valid' => $this->legacy_key(),
			'malformed' => [ 'not a registration' ],
			default => '',
		};
		add_user_meta( $user->ID, WebAuthn_Credential_Store::REGISTERED_KEY_LEGACY_META, $data );
		$before = $this->snapshot( $user );

		self::assertNull( $this->provider()->has_registered_credential( $user ) );
		self::assertSame( $before, $this->snapshot( $user ), 'legacy metadata and absent handle remain untouched' );
	}

	/** @return array<string, array{string}> */
	public function legacy_metadata_cases(): array {
		return [
			'valid legacy'          => [ 'valid' ],
			'malformed legacy'      => [ 'malformed' ],
			'empty legacy metadata' => [ 'empty' ],
		];
	}

	public function test_differently_cased_legacy_metadata_is_not_registration(): void {
		$user = $this->new_user();
		$key  = strtoupper( WebAuthn_Credential_Store::REGISTERED_KEY_LEGACY_META );
		add_user_meta( $user->ID, $key, 'not a legacy registration' );
		$before = $this->snapshot( $user );

		self::assertSame( [], get_user_meta( $user->ID, WebAuthn_Credential_Store::REGISTERED_KEY_LEGACY_META, false ) );
		self::assertFalse( $this->provider()->has_registered_credential( $user ) );
		self::assertSame( 'not a legacy registration', get_user_meta( $user->ID, $key, true ) );
		self::assertSame( $before, $this->snapshot( $user ) );
	}

	public function test_modern_record_takes_precedence_over_legacy_metadata(): void {
		$user = $this->new_user();
		$this->insert_modern_credential( $user );
		add_user_meta( $user->ID, WebAuthn_Credential_Store::REGISTERED_KEY_LEGACY_META, '' );
		$before = $this->snapshot( $user );

		self::assertTrue( $this->provider()->has_registered_credential( $user ) );
		self::assertSame( $before, $this->snapshot( $user ) );
	}

	public function test_missing_storage_is_unknown_and_restores_error_handling(): void {
		global $wpdb;

		$user = $this->new_user();
		$this->insert_modern_credential( $user );
		$before                   = $this->snapshot( $user );
		$original_table           = $wpdb->webauthn_credentials;
		$previous_suppress_errors = $wpdb->suppress_errors( false );

		try {
			$wpdb->webauthn_credentials = '';
			self::assertNull( $this->provider()->has_registered_credential( $user ), 'uninitialized table name' );

			$wpdb->webauthn_credentials = $wpdb->base_prefix . 'webauthn_status_test_missing';
			ob_start();
			try {
				self::assertNull( $this->provider()->has_registered_credential( $user ), 'missing credential table' );
				$output = ob_get_contents();
			} finally {
				ob_end_clean();
			}
			self::assertSame( '', $output, 'database diagnostics must not leak into a report' );
			self::assertFalse( $wpdb->suppress_errors( false ), 'prior error suppression restored' );
		} finally {
			$wpdb->webauthn_credentials = $original_table;
			$wpdb->suppress_errors( $previous_suppress_errors );
		}
		self::assertSame( $before, $this->snapshot( $user ) );
	}

	/** @dataProvider query_failure_cases */
	public function test_failed_query_is_unknown_and_does_not_reuse_stale_result( bool $throws ): void {
		global $wpdb;

		$user = $this->new_user();
		$this->insert_modern_credential( $user );
		$before  = $this->snapshot( $user );
		$table   = $wpdb->webauthn_credentials;
		$matched = false;
		$fail    = static function ( string $query ) use ( $table, $throws, &$matched ): string {
			if ( str_contains( $query, $table ) ) {
				$matched = true;
				if ( $throws ) {
					throw new RuntimeException( 'Synthetic query failure' );
				}
				return '';
			}
			return $query;
		};

		// Some database adapters can keep an old result when a new query is rejected.
		self::assertSame( '1', $wpdb->get_var( 'SELECT 1' ) );
		add_filter( 'query', $fail );
		try {
			self::assertNull( $this->provider()->has_registered_credential( $user ) );
		} finally {
			remove_filter( 'query', $fail );
		}
		self::assertTrue( $matched, 'the credential lookup was intercepted' );
		self::assertSame( $before, $this->snapshot( $user ) );
	}

	/** @return array<string, array{bool}> */
	public function query_failure_cases(): array {
		return [
			'thrown error'   => [ true ],
			'rejected query' => [ false ],
		];
	}

	public function test_existing_legacy_migration_and_revocation_still_work(): void {
		$user = $this->new_user();
		$key  = $this->legacy_key();
		add_user_meta( $user->ID, WebAuthn_Credential_Store::REGISTERED_KEY_LEGACY_META, $key );

		self::assertNull( $this->provider()->has_registered_credential( $user ) );

		// MadWizard 1.1.0's CoseKey::parseCbor() emits an implicit-nullable
		// deprecation on PHP 8.4+ at class load. Acknowledge only that exact
		// existing vendor notice, then restore the handler before migration.
		if ( PHP_VERSION_ID >= 80400 && ! class_exists( CoseKey::class, false ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test-only, exact vendor deprecation during autoload.
			set_error_handler(
				static function ( int $severity, string $message, string $file ): bool {
					return E_DEPRECATED === $severity
						&& str_ends_with( $file, '/vendor/madwizard/webauthn/src/Crypto/CoseKey.php' )
						&& str_contains( $message, 'CoseKey::parseCbor(): Implicitly marking parameter $endOffset as nullable is deprecated' );
				},
				E_DEPRECATED
			);
			try {
				self::assertTrue( class_exists( CoseKey::class ) );
			} finally {
				restore_error_handler();
			}
		}
		self::assertTrue( $this->provider()->is_available_for_user( $user ), 'existing migration still works' );
		self::assertTrue( $this->provider()->has_registered_credential( $user ) );
		self::assertTrue( ( new WebAuthn_Credential_Store() )->delete_user_key( $user, $key['keyHandle'] ) );
		self::assertFalse( $this->provider()->has_registered_credential( $user ) );
	}

	public function test_revoked_modern_registration_is_absent(): void {
		$user       = $this->new_user();
		$credential = $this->insert_modern_credential( $user );

		self::assertTrue( $this->provider()->has_registered_credential( $user ) );
		self::assertTrue( ( new WebAuthn_Credential_Store() )->delete_user_key( $user, $credential ) );
		self::assertFalse( $this->provider()->has_registered_credential( $user ) );
	}

	/**
	 * @group ms-required
	 */
	public function test_registration_is_scoped_to_network_user_not_site(): void {
		if ( ! is_multisite() ) {
			self::markTestSkipped( 'Network scope requires multisite.' );
		}

		$owner = $this->new_user();
		$other = $this->new_user();
		$this->insert_modern_credential( $owner );
		$site = self::factory()->blog->create();
		add_user_to_blog( $site, $owner->ID, 'subscriber' );
		$before = $this->snapshot( $owner, $other );

		switch_to_blog( $site );
		try {
			self::assertTrue( $this->provider()->has_registered_credential( $owner ) );
			self::assertFalse( $this->provider()->has_registered_credential( $other ) );
		} finally {
			restore_current_blog();
		}
		self::assertSame( $before, $this->snapshot( $owner, $other ) );
	}
}
