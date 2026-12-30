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
}
