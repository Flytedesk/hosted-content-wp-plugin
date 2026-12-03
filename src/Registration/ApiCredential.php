<?php
/**
 * Generates and verifies flytedesk's own API key for this site.
 *
 * @package Flytedesk\HostedContent
 */

declare( strict_types=1 );

namespace Flytedesk\HostedContent\Registration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The REST API ({@see \Flytedesk\HostedContent\Rest\Controller}) authenticates
 * with a key this plugin generates and owns outright - it is not a WordPress
 * user, not a WordPress Application Password, and {@see \Flytedesk\HostedContent\Rest\Controller::check_permission()}
 * never touches WordPress's own authentication system (cookies, nonces,
 * `is_user_logged_in()`, `current_user_can()`) to check it. That keeps this
 * integration point entirely independent of whatever WordPress accounts,
 * roles, or capabilities exist on the site - there is nothing for a site
 * owner to misconfigure on the WordPress side, and nothing for this plugin
 * to create, reuse, or clean up there either.
 *
 * Only a SHA-256 hash of the key is ever stored - the same property
 * WordPress's own Application Passwords have (plaintext is visible exactly
 * once, at issuance, and never persisted anywhere in recoverable form) - so a
 * compromised database dump does not itself hand over a usable key.
 * `hash_equals()` is used to compare an incoming request's key against that
 * hash, so the comparison doesn't leak timing information about how much of
 * the key matched.
 *
 * Rotation is two-phase, so a failed registration attempt can never cut
 * flytedesk's platform off. {@see issue()} creates an *unconfirmed* key: it
 * is valid at once (flytedesk may already hold it), but it does not replace
 * the confirmed key. Only {@see confirm_delivered()} - called once
 * sponsored.flytedesk.com has answered the registration request with HTTP
 * 200 - makes it the confirmed key, which invalidates the previous confirmed
 * key and every other unconfirmed one. An attempt that fails (network error
 * or a non-200 response) therefore leaves the key flytedesk already uses
 * working. Its own key also stays valid until the next confirmed delivery,
 * because a failure is ambiguous: a timeout or a 5xx can still mean the
 * request reached flytedesk and the key was stored there. A key that never
 * arrived is harmless, since nobody holds its plaintext.
 */
class ApiCredential {

	public const OPTION_KEY_HASH               = 'flytedesk_api_key_hash';
	public const OPTION_ISSUED_AT              = 'flytedesk_api_key_issued_at';
	public const OPTION_UNCONFIRMED_KEY_HASHES = 'flytedesk_api_key_unconfirmed_hashes';

	/**
	 * Every option this class owns, for `uninstall.php` (and
	 * {@see \Flytedesk\HostedContent\Plugin::deactivate()}) to remove
	 * completely via {@see delete_all_data()} - single source of truth so
	 * that a future option this class adds can't be forgotten there.
	 */
	private const ALL_OPTIONS = array(
		self::OPTION_KEY_HASH,
		self::OPTION_ISSUED_AT,
		self::OPTION_UNCONFIRMED_KEY_HASHES,
	);

	/**
	 * Generates a fresh API key, stores only its hash as an unconfirmed key,
	 * and returns the plaintext value - the only time it will ever be
	 * available. The confirmed key is left untouched: it keeps working until
	 * {@see confirm_delivered()} is called with this key.
	 */
	public function issue(): string {
		$key = $this->generate_key();

		$unconfirmed   = $this->get_unconfirmed_hashes();
		$unconfirmed[] = $this->hash( $key );

		update_option( self::OPTION_UNCONFIRMED_KEY_HASHES, $unconfirmed );

		return $key;
	}

	/**
	 * Makes `$key` (a value {@see issue()} returned) the one confirmed key,
	 * once flytedesk's platform has acknowledged receiving it. Invalidates
	 * the previous confirmed key and every other unconfirmed key, so a
	 * completed rotation leaves exactly one valid key.
	 */
	public function confirm_delivered( string $key ): void {
		update_option( self::OPTION_KEY_HASH, $this->hash( $key ) );
		update_option( self::OPTION_ISSUED_AT, current_time( 'mysql' ) );
		delete_option( self::OPTION_UNCONFIRMED_KEY_HASHES );
	}

	/**
	 * When the confirmed key was issued - empty until a registration
	 * attempt has been confirmed delivered.
	 */
	public function get_issued_at(): string {
		return (string) get_option( self::OPTION_ISSUED_AT, '' );
	}

	/**
	 * Timing-safe comparison against the confirmed key's hash and every
	 * unconfirmed key's hash. Returns false (rather than throwing) for an
	 * empty or never-issued key, so a REST request arriving before any
	 * registration attempt has ever run is simply unauthenticated, not a
	 * fatal error.
	 */
	public function verify( string $provided_key ): bool {
		if ( '' === $provided_key ) {
			return false;
		}

		$provided_hash  = $this->hash( $provided_key );
		$valid_hashes   = $this->get_unconfirmed_hashes();
		$valid_hashes[] = (string) get_option( self::OPTION_KEY_HASH, '' );

		foreach ( $valid_hashes as $valid_hash ) {
			if ( '' !== $valid_hash && hash_equals( $valid_hash, $provided_hash ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<string>
	 */
	private function get_unconfirmed_hashes(): array {
		$raw = get_option( self::OPTION_UNCONFIRMED_KEY_HASHES, array() );

		return is_array( $raw ) ? array_values( array_filter( $raw, 'is_string' ) ) : array();
	}

	/**
	 * Removes every option this class stores. Used by both
	 * {@see \Flytedesk\HostedContent\Plugin::deactivate()} - revoking access
	 * the moment the integration is turned off, the same way any other
	 * integration's access should be pulled - and `uninstall.php`. Unlike
	 * the WordPress-user-based design this replaced, there is no user to
	 * delete: clearing the stored hashes alone is enough to make every
	 * previously-issued key, confirmed or not, permanently unusable, since
	 * {@see verify()} has nothing left to compare it against.
	 */
	public function delete_all_data(): void {
		foreach ( self::ALL_OPTIONS as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * 256 bits of CSPRNG entropy, rendered as 64 hex characters - the same
	 * construction {@see Client::generate_token()} uses for the verification
	 * token, since both are machine-to-machine shared secrets rather than
	 * human-typed passwords.
	 */
	private function generate_key(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	private function hash( string $key ): string {
		return hash( 'sha256', $key );
	}
}
