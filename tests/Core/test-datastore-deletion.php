<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Collection deletes must leave the caller's transaction intact. */
class Test_Datastore_Deletion extends Noptin_Regression_Test_Case {

	/** Deleting the last match and repeating an empty delete must both allow rollback. */
	public function test_last_record_deletion_preserves_savepoint() {
		global $wpdb;
		$table = $wpdb->prefix . 'noptin_email_logs';
		$wpdb->query( "DELETE FROM $table" );
		$email = 'rollback@example.test';
		$id    = \Hizzle\Noptin\Emails\Logs\Main::create( 'send', 0, $email, 0 );
		$this->assertGreaterThan( 0, (int) $id );

		$wpdb->query( 'SAVEPOINT noptin_before_delete' );
		noptin()->db()->delete_where( array( 'email' => $email ), 'email_logs' );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) );
		noptin()->db()->delete_all( 'email_logs' );

		// A table reset would implicitly commit and destroy the caller's savepoint.
		$this->assertNotFalse( $wpdb->query( 'ROLLBACK TO SAVEPOINT noptin_before_delete' ) );
		$this->assertSame( $email, $wpdb->get_var( $wpdb->prepare( "SELECT email FROM $table WHERE id = %d", $id ) ) );
	}

	/** A failed log lookup must not prevent the independent task cleanup. */
	public function test_subscriber_cleanup_propagates_query_error() {
		$id = add_noptin_subscriber( array( 'email' => 'cleanup@example.test', 'status' => 'subscribed' ) );
		$this->assertTrue( is_numeric( $id ) );
		$task = \Hizzle\Noptin\Tasks\Main::get( 0 );
		$task->set_props( array( 'hook' => 'cleanup_fixture', 'subject' => 'cleanup@example.test', 'status' => 'complete' ) );
		$task_id = $task->save();
		$this->assertNotWPError( $task_id );
		$error = new WP_Error( 'lookup_failed', 'Lookup failed.', array( 'status' => 503 ) );
		$logs  = \Hizzle\Noptin\Emails\Logs\Main::get( 0 )->get_collection();
		add_filter( $logs->hook_prefix( 'pre_query' ), static function () use ( $error ) {
			return $error;
		} );
		$this->assertSame( $error, noptin_get_subscriber( $id )->delete( true ) );
		global $wpdb;
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}noptin_tasks WHERE id = %d", $task_id ) ) );
	}

	/** Fail the first and last records and allow the middle one to be removed. */
	public function test_record_failures_do_not_stop_bulk_deletion() {
		global $wpdb;
		$email = 'partial-delete@example.test';
		$logs  = \Hizzle\Noptin\Emails\Logs\Main::get( 0 )->get_collection();
		$ids   = array();
		for ( $i = 0; $i < 3; ++$i ) {
			$ids[] = (int) \Hizzle\Noptin\Emails\Logs\Main::create( 'send', 0, $email, 0 );
		}
		add_action( $logs->hook_prefix( 'before_delete', true ), static function ( $record ) use ( $ids ) {
			if ( $ids[1] !== $record->get_id() ) {
				throw new \Hizzle\Store\Store_Exception( 'delete_blocked', 'Blocked.', 409 );
			}
		} );
		$error = noptin()->db()->delete_where( array( 'email' => $email, 'order' => 'ASC' ), 'email_logs' );
		$this->assertWPError( $error );
		$data = $error->get_error_data();
		$this->assertSame( 1, $data['deleted'] );
		$this->assertSame( 2, $data['failed'] );
		$this->assertSame( array( $ids[0], $ids[2] ), array_column( $data['failures'], 'id' ) );
		$this->assertSame( array( 'delete_blocked', 'delete_blocked' ), array_column( $data['failures'], 'code' ) );
		$this->assertSame( 409, $data['failures'][0]['status'] );
		$this->assertSame( 'Blocked.', $data['failures'][0]['message'] );
		$remaining = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}noptin_email_logs WHERE email = %s ORDER BY id", $email ) );
		$this->assertSame( array( $ids[0], $ids[2] ), array_map( 'intval', $remaining ) );
	}

	/** Both queues are checked, but a failed cleanup must not enqueue a replacement. */
	public function test_health_check_replacement_requires_cleanup() {
		$hooks = array();
		$tasks = \Hizzle\Noptin\Tasks\Main::get( 0 )->get_collection();
		add_filter( $tasks->hook_prefix( 'pre_query' ), static function ( $result, $query ) use ( &$hooks ) {
			$hooks[] = $query->get( 'hook' );
			return new WP_Error( 'blocked', 'Blocked.' );
		}, 10, 2 );
		$before = did_action( $tasks->hook_prefix( 'created', true ) );
		$result = \Hizzle\Noptin\Emails\Bulk\Main::on_sending_limit_reached();
		$this->assertWPError( $result );
		$this->assertSame( array( 'noptin_send_bulk_emails', 'noptin_send_bulk_emails_health_check' ), $hooks );
		$this->assertSame( $hooks, $result->get_error_codes() );
		$this->assertSame( $before, did_action( $tasks->hook_prefix( 'created', true ) ) );
	}

	/** Third-party errors can carry arbitrary data rather than a REST status array. */
	public function test_object_error_data_does_not_interrupt_deletion() {
		$failed = $this->createMock( \Hizzle\Store\Record::class );
		$failed->method( 'get_id' )->willReturn( 51 );
		$failed->method( 'delete' )->willReturn( new WP_Error( 'blocked', 'Blocked.', new stdClass() ) );
		$next = $this->createMock( \Hizzle\Store\Record::class );
		$next->expects( $this->once() )->method( 'delete' )->willReturn( true );
		$query = $this->createMock( \Hizzle\Store\Query::class );
		$query->method( 'get_results' )->willReturn( array( $failed, $next ) );
		$collection = $this->getMockBuilder( \Hizzle\Store\Collection::class )
			->disableOriginalConstructor()->onlyMethods( array( 'query' ) )->getMock();
		$collection->method( 'query' )->willReturn( $query );
		$error = $collection->delete_where( array() );
		$this->assertWPError( $error );
		$data = $error->get_error_data();
		$this->assertSame( 1, $data['deleted'] );
		$this->assertSame( 51, $data['failures'][0]['id'] );
		$this->assertSame( 500, $data['status'] );
	}

	/** Invalid collections and query exceptions differ from successful empty deletes. */
	public function test_query_failures_and_empty_matches() {
		$db = noptin()->db();
		$this->assertTrue( $db->delete_where( array( 'email' => 'no-match@example.test' ), 'email_logs' ) );
		$this->assertWPError( $db->delete_where( array(), 'missing_collection' ) );
		$logs = \Hizzle\Noptin\Emails\Logs\Main::get( 0 )->get_collection();
		add_filter( $logs->hook_prefix( 'pre_query' ), static function () {
			throw new \Hizzle\Store\Store_Exception( 'lookup_blocked', 'Blocked.', 503 );
		} );
		$error = $db->delete_all( 'email_logs' );
		$this->assertWPError( $error );
		$this->assertSame( 'lookup_blocked', $error->get_error_code() );
		$this->assertSame( 503, $error->get_error_data()['status'] );
	}

	/** A rejected SQL delete must leave the record intact and skip success hooks. */
	public function test_failed_database_delete() {
		global $wpdb;
		$email = 'retain@example.test';
		$id    = \Hizzle\Noptin\Emails\Logs\Main::create( 'send', 0, $email, 0 );
		$logs  = \Hizzle\Noptin\Emails\Logs\Main::get( 0 )->get_collection();
		$hook  = $logs->hook_prefix( 'deleted', true );
		$count = did_action( $hook );
		$table = $logs->get_db_table_name();
		$block = static function ( $sql ) use ( $table ) {
			return 0 === strpos( $sql, 'DELETE FROM ' ) && false !== strpos( $sql, $table ) ? '' : $sql;
		};
		add_filter( 'query', $block );
		try {
			$error = noptin()->db()->delete_where( array( 'email' => $email ), 'email_logs' );
		} finally {
			remove_filter( 'query', $block );
		}
		$this->assertWPError( $error );
		$this->assertSame( 'hizzle_delete_failed', $error->get_error_code() );
		$this->assertSame( $count, did_action( $hook ) );
		$this->assertSame( $email, $wpdb->get_var( $wpdb->prepare( "SELECT email FROM %i WHERE id = %d", $table, $id ) ) );
	}
}
