<?php

use Hizzle\Noptin\Subscribers\Manage_Preferences;
use Hizzle\Noptin\Subscribers\Records;

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Tests extension hooks for subscriber-managed preferences. */
class Test_Manage_Preferences_Hooks extends Noptin_Regression_Test_Case {

	/** The action reports a persisted record after valid submissions, including unchanged saves. */
	public function test_successful_form_submissions_fire_the_preferences_saved_action() {
		wp_set_current_user( 0 );
		$email = 'save-preferences@example.test';
		$id = add_noptin_subscriber( array( 'email' => $email, 'first_name' => 'Before', 'status' => 'subscribed' ) );
		$subscriber = noptin_get_subscriber( $id );
		$this->assertTrue( $subscriber->exists() );

		$saved = array();
		add_action( 'noptin_subscriber_preferences_saved', static function ( $record ) use ( &$saved ) {
			$saved[] = array( $record->get_id(), noptin_get_subscriber( $record->get_id() )->get_first_name() );
			update_noptin_subscriber_meta( $record->get_id(), 'test_manual_preferences', '1' );
		} );
		$_POST = array(
			'noptin-manage-subscription-nonce' => 'invalid',
			'noptin-subscriber-key' => $subscriber->get_confirm_key(),
			'noptin_fields' => array( 'email' => $email, 'first_name' => 'After', 'status' => 'subscribed' ),
		);
		Manage_Preferences::maybe_add_update_subscriber();
		$this->assertSame( array(), $saved );

		$_POST['noptin-manage-subscription-nonce'] = wp_create_nonce( 'noptin-manage-subscription-nonce' );
		Manage_Preferences::maybe_add_update_subscriber();
		Manage_Preferences::maybe_add_update_subscriber();
		$this->assertSame( array( array( $id, 'After' ), array( $id, 'After' ) ), $saved );
		$this->assertSame( '1', get_noptin_subscriber_meta( $id, 'test_manual_preferences', true ) );
	}

	/** The guard can skip an addition for one recipient while allowing another through. */
	public function test_guard_can_skip_a_subscriber_field_addition() {
		$email = 'protected-preferences@example.test';
		$other_email = 'defaults-preferences@example.test';
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
		$other_id = add_noptin_subscriber( array( 'email' => $other_email, 'status' => 'subscribed' ) );
		update_noptin_subscriber_meta( $id, 'test_manual_preferences', '1' );
		add_filter( 'noptin_allow_automation_subscriber_field_add', static function ( $allow, $field, $recipient ) {
			return $allow && ( 'tags' !== $field || ! get_noptin_subscriber_meta( noptin_get_subscriber( $recipient )->get_id(), 'test_manual_preferences', true ) );
		}, 10, 3 );
		$this->assertTrue( Records::add_to_subscriber_field( array( 'email' => $email, 'tags' => array( 'Default' ) ), 'add_to_tags' ) );
		$this->assertNotContains( 'Default', (array) noptin_get_subscriber( $id )->get( 'tags' ) );
		$this->assertNotWPError( Records::add_to_subscriber_field( array( 'email' => $other_id, 'tags' => array( 'Default' ) ), 'add_to_tags' ) );
		$this->assertContains( 'Default', (array) noptin_get_subscriber( $other_id )->get( 'tags' ) );
	}
}
