<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** The legacy public logger remains callable without mutating subscriber history. */
class Test_Deprecated_Subscriber_Activity extends Noptin_Regression_Test_Case {
	/**
	 * Report deprecation while leaving activity, logs, and the old action untouched.
	 *
	 * @expectedDeprecated noptin_record_subscriber_activity
	 */
	public function test_logger_is_a_deprecated_no_op() {
		$id = add_noptin_subscriber( array( 'email' => 'legacy-activity@example.test', 'status' => 'pending' ) );
		$subscriber = noptin_get_subscriber( $id );
		$activity = array( array( 'time' => 1704067200, 'content' => 'Existing activity' ) );
		$subscriber->set_activity( $activity );
		$subscriber->save();
		$before = $subscriber->get_data( 'view' );
		$action_count = did_action( 'noptin_record_subscriber_activity' );
		$log_count = \Hizzle\Noptin\Emails\Logs\Main::query( array( 'email' => $subscriber->get_email() ), 'count' );
		$this->assertNull( noptin_record_subscriber_activity( $subscriber->get_email(), 'Must not be recorded' ) );
		$this->assertNull( noptin_record_subscriber_activity( 'invalid email', 'Must not be recorded' ) );
		$this->assertSame( $before, noptin_get_subscriber( $id )->get_data( 'view' ) );
		$this->assertSame( $activity, noptin_get_subscriber( $id )->get_activity() );
		$this->assertSame( $action_count, did_action( 'noptin_record_subscriber_activity' ) );
		$this->assertSame( $log_count, \Hizzle\Noptin\Emails\Logs\Main::query( array( 'email' => $subscriber->get_email() ), 'count' ) );
	}
}
