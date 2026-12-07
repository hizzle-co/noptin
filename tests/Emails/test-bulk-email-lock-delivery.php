<?php
/** Verify that an empty sender lock cannot stall a real newsletter batch. */

namespace Hizzle\Noptin\Tests\Bulk_Emails;

use Hizzle\Noptin\Emails\Bulk\Main;

require_once __DIR__ . '/base.php';

/** Exercise campaign persistence, recipients, and sending with a captured transport. */
class Test_Bulk_Email_Lock_Delivery extends Noptin_Emails_Test_Case {

	/** Recovery notices reclaim the bad lock without sending as a side effect. */
	public function test_recovery_notice_clears_invalid_lock_before_warning() {
		$this->assertTrue( Main::acquire_lock() );
		$this->campaign->save();
		update_post_meta( $this->campaign->id, '_noptin_sending_started', time() - HOUR_IN_SECONDS );
		update_option( Main::LOCK_KEY, '' );

		$recovery = Main::get_foreground_recovery_data();
		$this->assertIsArray( $recovery );
		$this->assertSame( $this->campaign->id, $recovery['campaignId'] );
		$this->assertFalse( get_option( Main::LOCK_KEY ) );
		$this->assertSame( 0, (int) get_post_meta( $this->campaign->id, '_noptin_sends', true ) );
	}

	/** The original production failure must recover and complete without manual cleanup. */
	public function test_empty_lock_does_not_stall_a_newsletter() {
		global $wpdb;
		$table = noptin()->db()->store->get( 'subscribers' )->get_db_table_name();
		$wpdb->query( "DELETE FROM $table" );
		$this->create_test_subscribers( 2 );
		add_option( Main::LOCK_KEY, '', '', false );
		\Noptin_Test_Email_Sender::reset();
		\Noptin_Test_Email_Sender::register();
		try {
			$this->campaign->save();
			$this->assertSame( 2, (int) get_post_meta( $this->campaign->id, '_noptin_sends', true ) );
			$this->assertSame( 1, (int) get_post_meta( $this->campaign->id, 'completed', true ) );
			$this->assertFalse( Main::is_process_running() );
			$this->assertFalse( get_option( Main::LOCK_KEY ) );
		} finally {
			\Noptin_Test_Email_Sender::unregister();
			\Noptin_Test_Email_Sender::reset();
		}
	}
}
