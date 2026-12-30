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

	/** Lookup errors reach subscriber callers and prevent further cleanup. */
	public function test_subscriber_cleanup_propagates_query_error() {
		$id = add_noptin_subscriber( array( 'email' => 'cleanup@example.test', 'status' => 'subscribed' ) );
		$this->assertTrue( is_numeric( $id ) );
		$error = new WP_Error( 'lookup_failed', 'Lookup failed.', array( 'status' => 503 ) );
		$logs  = \Hizzle\Noptin\Emails\Logs\Main::get( 0 )->get_collection();
		add_filter( $logs->hook_prefix( 'pre_query' ), static function () use ( $error ) {
			return $error;
		} );
		$this->assertSame( $error, noptin_get_subscriber( $id )->delete( true ) );
	}

	/** A failed first delete must not silently remove later records. */
	public function test_record_failure_stops_bulk_deletion() {
		global $wpdb;
		$email = 'stop-on-error@example.test';
		$logs  = \Hizzle\Noptin\Emails\Logs\Main::get( 0 )->get_collection();
		foreach ( array( 0, 1 ) as $result ) {
			\Hizzle\Noptin\Emails\Logs\Main::create( 'send', 0, $email, $result );
		}
		$calls = 0;
		add_action( $logs->hook_prefix( 'before_delete', true ), static function () use ( &$calls ) {
			++$calls;
			throw new \Hizzle\Store\Store_Exception( 'delete_blocked', 'Blocked.', 409 );
		} );
		$error = noptin()->db()->delete_where( array( 'email' => $email ), 'email_logs' );
		$this->assertWPError( $error );
		$this->assertSame( 'delete_blocked', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( 1, $calls );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}noptin_email_logs WHERE email = %s", $email ) ) );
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
