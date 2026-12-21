<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Subscribers\Manage_Preferences;

/** Preferences updates require ownership and preserve protected subscription state. */
class Test_Preferences_Policy extends Noptin_Regression_Test_Case {
	private $preference_state = array();

	/** Isolate the public form's per-request state and prevent confirmation delivery. */
	public function set_up() {
		parent::set_up();
		foreach ( array( 'error_message', 'success_message', 'updated_subscriber' ) as $key ) {
			$property = new ReflectionProperty( Manage_Preferences::class, $key );
			$property->setAccessible( true );
			$this->preference_state[ $key ] = $property->getValue();
			$property->setValue( null, 'updated_subscriber' === $key ? false : '' );
		}
		add_filter( 'noptin_should_send_double_optin_email', '__return_false' );
		add_filter( 'get_noptin_option_double_optin', '__return_false' );
		wp_set_current_user( 0 );
	}

	/** Restore request state so order-dependent success/error messages cannot leak. */
	public function tear_down() {
		foreach ( $this->preference_state as $key => $value ) {
			$property = new ReflectionProperty( Manage_Preferences::class, $key );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
		parent::tear_down();
	}

	/**
	 * Create one persisted profile.
	 *
	 * @param string $status Initial subscriber status.
	 * @return object Saved subscriber.
	 */
	private function subscriber( $status = 'subscribed' ) {
		$record = noptin_get_subscriber( 0 );
		$record->set_email( wp_generate_uuid4() . '@example.test' );
		$record->set_first_name( 'Original' );
		$record->set_status( $status );
		$this->assertFalse( is_wp_error( $record->save() ) );
		return $record;
	}

	/**
	 * Submit a normal preferences request through the production handler.
	 *
	 * @param array  $fields Submitted fields.
	 * @param string $key Optional subscriber key from the fixture.
	 */
	private function submit( $fields, $key = '' ) {
		$_POST = array(
			'noptin-manage-subscription-nonce' => wp_create_nonce( 'noptin-manage-subscription-nonce' ),
			'noptin-subscriber-key' => $key,
			'noptin_fields' => wp_slash( $fields ),
		);
		Manage_Preferences::maybe_add_update_subscriber();
	}

	/**
	 * Existing profiles may be edited only by the linked recipient or matching logged-in owner.
	 *
	 * @return array Authenticated-owner mode, key mode, and whether editing is allowed.
	 */
	public static function ownership_cases() {
		return array(
			'anonymous-no-key' => array( 'anonymous', 'none', false ),
			'anonymous-linked' => array( 'anonymous', 'valid', true ),
			'anonymous-invalid-key' => array( 'anonymous', 'invalid', false ),
			'logged-in-owner' => array( 'owner', 'none', true ),
			'logged-in-other' => array( 'other', 'none', false ),
			'logged-in-other-linked' => array( 'other', 'valid', true ),
		);
	}

	/**
	 * Changing a name must not grant edits to a neighboring subscriber.
	 *
	 * @dataProvider ownership_cases
	 * @param string $owner Login relationship.
	 * @param string $key_mode Subscriber-key mode.
	 * @param bool   $allowed Expected update permission.
	 */
	public function test_existing_profile_ownership( $owner, $key_mode, $allowed ) {
		$person = $this->subscriber();
		$neighbor = $this->subscriber();
		if ( 'anonymous' !== $owner ) {
			wp_set_current_user( self::factory()->user->create( array(
				'role' => 'subscriber', 'user_email' => 'owner' === $owner ? $person->get_email() : wp_generate_uuid4() . '@example.test',
			) ) );
		}
		$key = 'valid' === $key_mode ? $person->get_confirm_key() : ( 'invalid' === $key_mode ? 'invalid-preferences-fixture' : '' );
		$this->submit( array( 'email' => $person->get_email(), 'first_name' => 'Updated' ), $key );
		$this->assertSame( $allowed ? 'Updated' : 'Original', noptin_get_subscriber( $person->get_id() )->get_first_name() );
		$this->assertSame( 'Original', noptin_get_subscriber( $neighbor->get_id() )->get_first_name() );
	}

	/**
	 * Only subscribed/unsubscribed states are editable by the public checkbox.
	 *
	 * @return array Current, requested, and expected status.
	 */
	public static function status_cases() {
		$cases = array();
		foreach ( array( 'pending', 'subscribed', 'unsubscribed', 'inactive', 'bounced', 'complained', 'blocked' ) as $current ) {
			foreach ( array( 'subscribed', 'unsubscribed' ) as $requested ) {
				$cases[ $current . '-to-' . $requested ] = array(
					$current, $requested, in_array( $current, array( 'subscribed', 'unsubscribed' ), true ) ? $requested : $current,
				);
			}
		}
		return $cases;
	}

	/**
	 * A preferences link cannot clear a block, bounce, complaint, or pending confirmation.
	 *
	 * @dataProvider status_cases
	 * @param string $current Saved status.
	 * @param string $requested Submitted status.
	 * @param string $expected Allowed status.
	 */
	public function test_protected_statuses( $current, $requested, $expected ) {
		$person = $this->subscriber( $current );
		$this->submit( array( 'email' => $person->get_email(), 'status' => $requested ), $person->get_confirm_key() );
		$this->assertSame( $expected, noptin_get_subscriber( $person->get_id() )->get_status() );
	}

	/** A recipient key must not update another existing address or expose protected properties. */
	public function test_address_changes_and_forged_internal_fields_preserve_originals() {
		$person = $this->subscriber();
		$other = $this->subscriber();
		$this->submit( array( 'email' => $other->get_email(), 'first_name' => 'Forged' ), $person->get_confirm_key() );
		$this->assertSame( 'Original', noptin_get_subscriber( $other->get_id() )->get_first_name() );
		$this->submit( array(
			'email' => $person->get_email(), 'first_name' => 'Allowed', 'id' => $other->get_id(),
			'confirm_key' => 'forged-value', 'total_emails_sent' => 500, 'source' => 'Forged source',
		), $person->get_confirm_key() );
		$saved = noptin_get_subscriber( $person->get_id() );
		$this->assertSame( 'Allowed', $saved->get_first_name() );
		$this->assertSame( $person->get_confirm_key(), $saved->get_confirm_key() );
		$this->assertSame( 0, (int) $saved->get( 'total_emails_sent' ) );
		$this->assertNotSame( 'Forged source', $saved->get( 'source' ) );
	}

	/** A new address starts its own pending subscription rather than rewriting the old one. */
	public function test_new_address_requires_its_own_confirmation() {
		$person = $this->subscriber();
		$new_email = wp_generate_uuid4() . '@example.test';
		add_filter( 'get_noptin_option_double_optin', '__return_true', 20 );
		$this->submit( array( 'email' => $new_email, 'first_name' => 'New profile', 'status' => 'subscribed' ), $person->get_confirm_key() );
		$this->assertSame( 'pending', noptin_get_subscriber( $new_email )->get_status() );
		$this->assertSame( 'subscribed', noptin_get_subscriber( $person->get_id() )->get_status() );
		$this->assertSame( 'Original', noptin_get_subscriber( $person->get_id() )->get_first_name() );
		$this->assertSame( $person->get_email(), noptin_get_subscriber( $person->get_id() )->get_email() );
	}

	/** Malformed field and nonce structures must not warn or write anything. */
	public function test_malformed_requests_are_rejected_without_writes() {
		$person = $this->subscriber();
		foreach ( array( 'not-an-array', 10, true, array( 'email' => array( $person->get_email() ) ) ) as $fields ) {
			$_POST = array(
				'noptin-manage-subscription-nonce' => wp_create_nonce( 'noptin-manage-subscription-nonce' ),
				'noptin_fields' => $fields,
			);
			Manage_Preferences::maybe_add_update_subscriber();
			$this->assertSame( 'Original', noptin_get_subscriber( $person->get_id() )->get_first_name() );
		}
		$_POST = array(
			'noptin-manage-subscription-nonce' => array( 'invalid' ),
			'noptin_fields' => array( 'email' => $person->get_email(), 'first_name' => 'Forged' ),
		);
		Manage_Preferences::maybe_add_update_subscriber();
		$this->assertSame( 'Original', noptin_get_subscriber( $person->get_id() )->get_first_name() );
	}
}
