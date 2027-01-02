<?php

namespace WildWolf\WordPress\TwoFactorWebAuthn;

use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\{
	MadWizard\WebAuthn\Credential\CredentialId,
	MadWizard\WebAuthn\Credential\CredentialStoreInterface,
	MadWizard\WebAuthn\Credential\UserCredentialInterface,
	MadWizard\WebAuthn\Credential\UserHandle,
	MadWizard\WebAuthn\Crypto\CoseKey,
	MadWizard\WebAuthn\Server\Registration\RegistrationResultInterface,
};
use Throwable;
use WP_User;
use wpdb;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- we intentionally do not use cache; otherwise, with a shared memcached server + object cache credentials may leak.

/**
 * @psalm-type CredentialRow = object{id: positive-int, user_handle: string, credential_id: string, public_key: string, counter: numeric-string, name: string, added: numeric-string, last_used: numeric-string, u2f: numeric-string}
 * @psalm-type CredentialRowArray = array{user_handle: string, credential_id: string, public_key: string, counter: int, name: string, added: int, last_used: int, u2f: int}
 */
final class WebAuthn_Credential_Store implements CredentialStoreInterface {
	const REGISTERED_KEY_LEGACY_META = '_two_factor_fido_u2f_registered_key'; // Same as \Two_Factor_FIDO_U2F::REGISTERED_KEY_USER_META_KEY, which could be unavailable

	/**
	 * @global wpdb $wpdb
	 * @psalm-return CredentialRow|null
	 */
	public function get_credential_by_id( CredentialId $id ): ?object {
		/** @var wpdb $wpdb */
		global $wpdb;

		/** @psalm-var CredentialRow|null */
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->webauthn_credentials} WHERE credential_id = %s", $id->toString() ) );
	}

	public function findCredential( CredentialId $credentialId ): ?UserCredentialInterface {
		$credential = $this->get_credential_by_id( $credentialId );
		if ( $credential ) {
			return new WebAuthn_User_Credential(
				$credentialId,
				CoseKey::fromString( $credential->public_key ),
				UserHandle::fromString( $credential->user_handle )
			);
		}

		return null;
	}

	public function getSignatureCounter( CredentialId $credentialId ): ?int {
		$credential = $this->get_credential_by_id( $credentialId );
		return $credential ? (int) $credential->counter : null;
	}

	/**
	 * @global wpdb $wpdb
	 */
	public function updateSignatureCounter( CredentialId $credentialId, int $counter ): void {
		/** @var wpdb $wpdb */
		global $wpdb;

		$wpdb->update(
			$wpdb->webauthn_credentials,
			[ 'counter' => $counter ],
			[ 'credential_id' => $credentialId->toString() ],
			'%d',
			'%s'
		);
	}

	/**
	 * @global wpdb $wpdb
	 * @return CredentialId[]
	 */
	public function getUserCredentialIds( UserHandle $userHandle ): array {
		/** @var wpdb $wpdb */
		global $wpdb;

		/** @psalm-var object{credential_id: string}[] */
		$ids = $wpdb->get_results( $wpdb->prepare( "SELECT credential_id FROM {$wpdb->webauthn_credentials} WHERE user_handle = %s", $userHandle->toString() ) );
		return array_map( fn ( $c ): CredentialId => CredentialId::fromString( $c->credential_id ), $ids );
	}

	/**
	 * @psalm-return CredentialRow[]
	 * @global wpdb $wpdb
	 */
	public static function get_user_keys( WP_User $user ): array {
		/** @var wpdb $wpdb */
		global $wpdb;

		$wauser = WebAuthn_User::get_for( $user );
		$handle = $wauser->get_user_handle_if_exists();
		/** @psalm-var CredentialRow[] $modern */
		$modern = $handle ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->webauthn_credentials} WHERE user_handle = %s", $handle->toString() ) ) : [];
		if ( empty( $modern ) ) {
			/** @var array */
			$legacy = get_user_meta( $user->ID, self::REGISTERED_KEY_LEGACY_META, false );
			if ( ! empty( $legacy ) ) {
				if ( ! $handle ) {
					$handle = $wauser->generate_and_save_handle();
				}

				Credential_Migrator::migrate( $user, $handle );
				/** @psalm-var CredentialRow[] $modern */
				$modern = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->webauthn_credentials} WHERE user_handle = %s", $handle->toString() ) );
			}
		}

		return $modern;
	}

	/**
	 * @psalm-return CredentialRowArray|null
	 * @global wpdb $wpdb
	 */
	public function save_user_key( string $key_name, RegistrationResultInterface $result ): ?array {
		/** @var wpdb $wpdb */
		global $wpdb;

		/** @psalm-var CredentialRowArray */
		$credential = [
			'user_handle'   => $result->getUserHandle()->toString(),
			'credential_id' => $result->getCredentialId()->toString(),
			'public_key'    => $result->getPublicKey()->toString(),
			'counter'       => $result->getSignatureCounter(),
			'name'          => $key_name ?: __( 'New Key', 'two-factor-provider-webauthn' ),
			'added'         => time(),
			'last_used'     => time(),
			'u2f'           => 0,
		];

		$result = $wpdb->insert( $wpdb->webauthn_credentials, $credential, [ '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%d' ] );
		return false !== $result ? $credential : null;
	}

	/**
	 * @global wpdb $wpdb
	 */
	public function delete_user_key( WP_User $user, string $credential_id ): bool {
		/** @var wpdb $wpdb */
		global $wpdb;

		$handle = WebAuthn_User::get_for( $user )->getUserHandle();
		/** @var mixed[] $legacy */
		$legacy  = get_user_meta( $user->ID, self::REGISTERED_KEY_LEGACY_META, false );
		$removed = [];
		/** @var mixed $data */
		foreach ( $legacy as $data ) {
			if ( is_array( $data ) && isset( $data['keyHandle'] ) && $credential_id === $data['keyHandle'] && ! in_array( $data, $removed, true ) ) {
				// Remove the migration source first so a failed cleanup cannot resurrect a deleted key.
				/** @psalm-var positive-int $user_id */
				$user_id = $user->ID;
				if ( ! delete_user_meta( $user_id, self::REGISTERED_KEY_LEGACY_META, wp_slash( $data ) ) ) {
					return false;
				}

				// delete_user_meta() removes all entries with the same value.
				$removed[] = $data;
			}
		}

		$deleted = $wpdb->delete(
			$wpdb->webauthn_credentials,
			[
				'user_handle'   => $handle->toString(),
				'credential_id' => $credential_id,
			],
			[ '%s', '%s' ]
		);

		return false !== $deleted;
	}

	/**
	 * @global wpdb $wpdb
	 */
	public function update_last_used_date( CredentialId $credentialId, int $when ): void {
		/** @var wpdb $wpdb */
		global $wpdb;

		$wpdb->update(
			$wpdb->webauthn_credentials,
			[ 'last_used' => $when ],
			[ 'credential_id' => $credentialId->toString() ],
			'%d',
			'%s'
		);
	}

	/**
	 * @global wpdb $wpdb
	 */
	public function rename_key( WP_User $user, string $credential_id, string $new_name ): bool {
		/** @var wpdb $wpdb */
		global $wpdb;

		$handle   = WebAuthn_User::get_for( $user )->getUserHandle();
		$affected = $wpdb->update(
			$wpdb->webauthn_credentials,
			[ 'name' => $new_name ],
			[
				'user_handle'   => $handle->toString(),
				'credential_id' => $credential_id,
			],
			'%s',
			'%s'
		);

		return $affected > 0;
	}

	/**
	 * Inspect registered credentials without loading key material or migrating U2F metadata.
	 *
	 * @return bool|null True for an existing modern credential row owned by the user;
	 *                   false for an existing account with neither modern rows nor legacy metadata;
	 *                   null if the result is unknown (legacy-only, invalid user, or storage unavailable
	 *                   when the database layer returns control).
	 * @global wpdb $wpdb
	 * @psalm-api
	 */
	public static function has_registered_credential( WP_User $user ): ?bool {
		global $wpdb;

		if ( ! $user->exists() || empty( $wpdb->webauthn_users ) || empty( $wpdb->webauthn_credentials ) ) {
			return null;
		}

		// One scalar query avoids loading credential IDs, public keys, handles or
		// serialized legacy metadata, and observes the account and both stores together.
		// Compare the legacy key byte-for-byte as the WordPress metadata cache does.
		/** @psalm-var positive-int $user_id */
		$user_id = $user->ID;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are initialized by WordPress and the plugin schema.
		// phpcs:disable WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- A scalar lookup must check the account and both stores in the same statement.
		$sql = $wpdb->prepare(
			"SELECT CASE
				WHEN EXISTS (
					SELECT 1 FROM {$wpdb->webauthn_credentials} AS credentials
					INNER JOIN {$wpdb->webauthn_users} AS users ON users.user_handle = credentials.user_handle
					WHERE users.user_id = account.ID
				) THEN 1
				WHEN EXISTS (
					SELECT 1 FROM {$wpdb->usermeta}
					WHERE user_id = account.ID AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY)
				) THEN NULL
				ELSE 0 END
			FROM {$wpdb->users} AS account
			WHERE account.ID = %d",
			self::REGISTERED_KEY_LEGACY_META,
			$user_id
		);
		// phpcs:enable WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_string( $sql ) || '' === $sql ) {
			return null;
		}

		// A missing account, missing table or failed query is unknown.
		// Fatal database handling remains the responsibility of WordPress.
		// Avoid emitting database diagnostics into a caller's report and restore
		// the prior error handling immediately, including on failure.
		$previous = $wpdb->suppress_errors( true );
		try {
			// A rejected query can leave the previous result in wpdb. Require
			// one successful SELECT result row before reading its scalar value.
			// A deleted account produces no row.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
			if ( 1 !== $wpdb->query( $sql ) || '' !== $wpdb->last_error ) {
				return null;
			}

			/** @var mixed $value */
			$value = $wpdb->get_var(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Reads the successfully queried result without executing SQL.

			return match ( $value ) {
				'1', 1 => true,
				'0', 0 => false,
				default => null,
			};
		} catch ( Throwable $exception ) {
			return null;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}
}
