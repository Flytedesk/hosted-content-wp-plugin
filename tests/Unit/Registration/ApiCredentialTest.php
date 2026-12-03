<?php
/**
 * @package Flytedesk\HostedContent
 */

declare( strict_types=1 );

namespace Flytedesk\HostedContent\Tests\Unit\Registration;

use Brain\Monkey\Functions;
use Flytedesk\HostedContent\Registration\ApiCredential;
use Flytedesk\HostedContent\Tests\Unit\BrainMonkeyTestCase;

final class ApiCredentialTest extends BrainMonkeyTestCase {

	/**
	 * In-memory stand-in for the options table, shared by the
	 * get_option()/update_option()/delete_option() stubs set up in
	 * {@see setUp()}, so each test exercises issue/confirm/verify as one
	 * sequence against the same stored state.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();

		$this->options = array();

		Functions\when( 'current_time' )->justReturn( '2026-09-22 12:00:00' );
		Functions\when( 'get_option' )->alias(
			fn ( string $option, $fallback = false ) => array_key_exists( $option, $this->options ) ? $this->options[ $option ] : $fallback
		);
		Functions\when( 'update_option' )->alias(
			function ( string $option, $value ): bool {
				$this->options[ $option ] = $value;

				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $option ): bool {
				unset( $this->options[ $option ] );

				return true;
			}
		);
	}

	public function test_issue_returns_a_64_character_hex_key_and_stores_only_its_hash_as_unconfirmed(): void {
		$key = ( new ApiCredential() )->issue();

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $key );
		$this->assertSame( array( hash( 'sha256', $key ) ), $this->options[ ApiCredential::OPTION_UNCONFIRMED_KEY_HASHES ] );
		$this->assertArrayNotHasKey( ApiCredential::OPTION_KEY_HASH, $this->options );
		$this->assertArrayNotHasKey( ApiCredential::OPTION_ISSUED_AT, $this->options );
	}

	public function test_issue_generates_a_different_key_on_each_call(): void {
		$credential = new ApiCredential();

		$this->assertNotSame( $credential->issue(), $credential->issue() );
	}

	public function test_an_issued_key_verifies_before_it_is_confirmed(): void {
		$credential = new ApiCredential();
		$key        = $credential->issue();

		$this->assertTrue( $credential->verify( $key ) );
	}

	public function test_issuing_a_new_key_keeps_the_confirmed_key_valid(): void {
		$credential = new ApiCredential();
		$confirmed  = $credential->issue();
		$credential->confirm_delivered( $confirmed );

		$unconfirmed = $credential->issue();

		$this->assertTrue( $credential->verify( $confirmed ) );
		$this->assertTrue( $credential->verify( $unconfirmed ) );
	}

	public function test_confirm_delivered_makes_the_key_the_only_valid_one(): void {
		$credential = new ApiCredential();
		$old        = $credential->issue();
		$credential->confirm_delivered( $old );
		$failed_retry = $credential->issue();
		$new          = $credential->issue();

		$credential->confirm_delivered( $new );

		$this->assertTrue( $credential->verify( $new ) );
		$this->assertFalse( $credential->verify( $old ) );
		$this->assertFalse( $credential->verify( $failed_retry ) );
		$this->assertSame( hash( 'sha256', $new ), $this->options[ ApiCredential::OPTION_KEY_HASH ] );
		$this->assertSame( '2026-09-22 12:00:00', $this->options[ ApiCredential::OPTION_ISSUED_AT ] );
		$this->assertArrayNotHasKey( ApiCredential::OPTION_UNCONFIRMED_KEY_HASHES, $this->options );
	}

	public function test_get_issued_at_is_empty_until_a_key_is_confirmed(): void {
		$credential = new ApiCredential();
		$key        = $credential->issue();

		$this->assertSame( '', $credential->get_issued_at() );

		$credential->confirm_delivered( $key );

		$this->assertSame( '2026-09-22 12:00:00', $credential->get_issued_at() );
	}

	public function test_verify_returns_false_for_the_wrong_key(): void {
		$credential = new ApiCredential();
		$credential->confirm_delivered( $credential->issue() );
		$credential->issue();

		$this->assertFalse( $credential->verify( 'a-wrong-guess' ) );
	}

	public function test_verify_returns_false_for_an_empty_provided_key(): void {
		$credential = new ApiCredential();
		$credential->issue();

		$this->assertFalse( $credential->verify( '' ) );
	}

	public function test_verify_returns_false_when_no_key_has_ever_been_issued(): void {
		$this->assertFalse( ( new ApiCredential() )->verify( 'anything' ) );
	}

	public function test_delete_all_data_invalidates_confirmed_and_unconfirmed_keys(): void {
		$credential = new ApiCredential();
		$confirmed  = $credential->issue();
		$credential->confirm_delivered( $confirmed );
		$unconfirmed = $credential->issue();

		$credential->delete_all_data();

		$this->assertFalse( $credential->verify( $confirmed ) );
		$this->assertFalse( $credential->verify( $unconfirmed ) );
		$this->assertSame( array(), $this->options );
	}
}
