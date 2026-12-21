<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Subscriber deletion reports persistence results and scopes its associated cleanup. */
class Test_Subscriber_Deletion extends Noptin_Regression_Test_Case {
	/** Removal returns success, clears associated metadata/logs/tasks, and preserves neighbors. */
	public function test_delete_reports_success_and_cleans_only_its_own_records() {
		$id = add_noptin_subscriber( array( 'email' => wp_generate_uuid4() . '@example.test' ) );
		$neighbor = add_noptin_subscriber( array( 'email' => wp_generate_uuid4() . '@example.test' ) );
		$person = noptin_get_subscriber( $id );
		$other = noptin_get_subscriber( $neighbor );
		update_noptin_subscriber_meta( $id, 'delete_fixture', 'value' );
		$own_log = \Hizzle\Noptin\Emails\Logs\Main::create( 'send', 1, $person->get_email(), '1' );
		$other_log = \Hizzle\Noptin\Emails\Logs\Main::create( 'send', 1, $other->get_email(), '1' );
		$own_task = create_noptin_background_task( array( 'hook' => 'delete_fixture', 'subject' => $person->get_email(), 'args' => array(), 'status' => 'complete' ) );
		$other_task = create_noptin_background_task( array( 'hook' => 'delete_fixture', 'subject' => $other->get_email(), 'args' => array(), 'status' => 'complete' ) );
		$own_task_id = $own_task->get_id();
		$this->assertTrue( $person->delete( true ) );
		$this->assertFalse( noptin_get_subscriber( $id )->exists() );
		$this->assertSame( '', get_noptin_subscriber_meta( $id, 'delete_fixture', true ) );
		$this->assertSame( 0, (int) \Hizzle\Noptin\Emails\Logs\Main::query( array( 'id' => $own_log ), 'count' ) );
		$this->assertSame( 0, (int) \Hizzle\Noptin\Tasks\Main::query( array( 'id' => $own_task_id ), 'count' ) );
		$this->assertTrue( noptin_get_subscriber( $neighbor )->exists() );
		$this->assertTrue( \Hizzle\Noptin\Emails\Logs\Main::get( $other_log )->exists() );
		$this->assertTrue( \Hizzle\Noptin\Tasks\Main::get( $other_task->get_id() )->exists() );
		$this->assertFalse( $person->delete( true ) );
	}

	/** Store errors remain visible to callers and leave the original subscriber intact. */
	public function test_delete_propagates_store_errors() {
		$id = add_noptin_subscriber( array( 'email' => wp_generate_uuid4() . '@example.test' ) );
		add_action( 'noptin_subscriber_before_delete', static function () {
			throw new \Hizzle\Store\Store_Exception( 'deletion_fixture_failed', 'Isolated subscriber deletion failure.' );
		} );
		$result = noptin_get_subscriber( $id )->delete( true );
		$this->assertWPError( $result );
		$this->assertSame( 'deletion_fixture_failed', $result->get_error_code() );
		$this->assertTrue( noptin_get_subscriber( $id )->exists() );
	}
}
