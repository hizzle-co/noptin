<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Legacy lifecycle backfills preserve historical instants and avoid automatic execution. */
class Test_Subscriber_Activity_Migration extends Noptin_Regression_Test_Case {
	/**
	 * Create an isolated subscriber with a historical date and explicit legacy activity.
	 *
	 * @param string $status Subscriber status.
	 * @param array  $activity Legacy activity entries.
	 * @return \Hizzle\Noptin\Subscribers\Subscriber
	 */
	private function subscriber( $status = 'subscribed', $activity = array() ) {
		$id = add_noptin_subscriber( array( 'email' => wp_generate_uuid4() . '@example.test', 'status' => $status ) );
		$this->assertTrue( is_numeric( $id ) );
		$subscriber = noptin_get_subscriber( $id );
		// These fixtures represent pre-lifecycle data or explicitly seed their own event rows.
		global $wpdb;
		// Datastore delete_where() truncates empty tables and commits the test transaction.
		$wpdb->delete( $wpdb->prefix . 'noptin_email_logs', array( 'email' => $subscriber->get_email(), 'activity' => 'subscriber_activated' ) );
		$subscriber->set( 'date_created', 1704067200 );
		$subscriber->set_activity( $activity );
		$this->assertFalse( is_wp_error( $subscriber->save() ) );
		return $subscriber;
	}

	/**
	 * Retrieve lifecycle event timestamps without depending on result order.
	 *
	 * @param \Hizzle\Noptin\Subscribers\Subscriber $subscriber Subscriber fixture.
	 * @return array Lifecycle events and UTC timestamps.
	 */
	private function events( $subscriber ) {
		$logs = \Hizzle\Noptin\Emails\Logs\Main::query( array( 'email' => $subscriber->get_email(), 'per_page' => 100 ) );
		$events = array();
		foreach ( $logs as $log ) {
			$this->assertSame( 0, (int) $log->get( 'campaign_id' ) );
			$events[] = array( $log->get( 'activity' ), $log->get( 'date_created' )->getTimestamp() );
		}
		usort( $events, static function ( $a, $b ) { return $a[1] <=> $b[1]; } );
		return $events;
	}

	/** Confirmation takes precedence over creation and original activity stays intact. */
	public function test_confirmation_and_transitions_are_migrated_once() {
		$activity = array(
			array( 'time' => 1704153600, 'content' => 'Confirmed email address' ),
			array( 'time' => 1704240000, 'content' => 'Unsubscribed from the newsletter' ),
			array( 'time' => 1704326400, 'content' => 'Re-subscribed to the newsletter' ),
			array( 'time' => 1704412800, 'content' => 'An unrelated support note' ),
		);
		$subscriber = $this->subscriber( 'subscribed', $activity );
		$this->assertSame( array(), $this->events( $subscriber ) );
		$ids = $subscriber->migrate_activity();
		$this->assertCount( 3, $ids );
		$this->assertSame( array(
			array( 'subscriber_activated', 1704153600 ),
			array( 'subscriber_deactivated', 1704240000 ),
			array( 'subscriber_activated', 1704326400 ),
		), $this->events( $subscriber ) );
		$this->assertSame( $ids, noptin_get_subscriber( $subscriber->get_id() )->migrate_activity() );
		$this->assertCount( 3, $this->events( $subscriber ) );
		$this->assertSame( $activity, noptin_get_subscriber( $subscriber->get_id() )->get_activity() );
	}

	/** Current subscribed and unsubscribed records use the creation-date fallback. */
	public function test_creation_fallback_for_subscribed_and_unsubscribed() {
		foreach ( array( 'subscribed', 'unsubscribed' ) as $status ) {
			$subscriber = $this->subscriber( $status );
			$this->assertCount( 1, $subscriber->migrate_activity() );
			$this->assertSame( array( array( 'subscriber_activated', 1704067200 ) ), $this->events( $subscriber ) );
		}
	}

	/** Pending and other inactive records need historical evidence of activation. */
	public function test_no_activation_without_current_or_historical_evidence() {
		foreach ( array( 'pending', 'inactive', 'bounced', 'complained', 'blocked' ) as $status ) {
			$subscriber = $this->subscriber( $status );
			$this->assertSame( array(), $subscriber->migrate_activity() );
			$this->assertSame( array(), $this->events( $subscriber ) );
		}
	}

	/** An old unsubscribe establishes activity even when the current status is inactive. */
	public function test_historical_unsubscribe_establishes_initial_activation() {
		$subscriber = $this->subscriber( 'inactive', array( array( 'time' => 1704240000, 'content' => 'Unsubscribed from the newsletter' ) ) );
		$this->assertCount( 2, $subscriber->migrate_activity() );
		$this->assertSame( array(
			array( 'subscriber_activated', 1704067200 ),
			array( 'subscriber_deactivated', 1704240000 ),
		), $this->events( $subscriber ) );
	}

	/** Later confirmations are activations, with same-second confirmation/resubscription deduplicated. */
	public function test_repeated_confirmations_and_same_second_events() {
		$subscriber = $this->subscriber( 'blocked', array(
			array( 'time' => 1704326400, 'content' => 'Confirmed email address' ),
			array( 'time' => 1704153600, 'content' => 'Confirmed email address' ),
			array( 'time' => 1704326400, 'content' => 'Re-subscribed to the newsletter' ),
		) );
		$this->assertCount( 2, $subscriber->migrate_activity() );
		$this->assertSame( array(
			array( 'subscriber_activated', 1704153600 ),
			array( 'subscriber_activated', 1704326400 ),
		), $this->events( $subscriber ) );
	}

	/** Malformed entries cannot create fabricated events or disturb unrelated activity. */
	public function test_malformed_activity_is_ignored() {
		$activity = array( null, 'invalid', array( 'content' => 'Confirmed email address' ), array( 'time' => 'invalid', 'content' => 'Confirmed email address' ), array( 'time' => 0, 'content' => 'Unsubscribed from the newsletter' ) );
		$subscriber = $this->subscriber( 'subscribed', $activity );
		$this->assertCount( 1, $subscriber->migrate_activity() );
		$this->assertSame( array( array( 'subscriber_activated', 1704067200 ) ), $this->events( $subscriber ) );
		$this->assertSame( $activity, $subscriber->get_activity() );
	}

	/** A failed insert leaves the source intact and retry reuses successful earlier inserts. */
	public function test_failed_insert_can_be_retried_without_duplicates() {
		$activity = array( array( 'time' => 1704240000, 'content' => 'Unsubscribed from the newsletter' ) );
		$subscriber = $this->subscriber( 'unsubscribed', $activity );
		add_action( 'noptin_email_log_before_create', array( $this, 'fail_deactivation_insert' ) );
		$result = $subscriber->migrate_activity();
		$this->assertWPError( $result );
		$this->assertSame( 'test_log_insert_failed', $result->get_error_code() );
		$this->assertSame( $activity, $subscriber->get_activity() );
		remove_action( 'noptin_email_log_before_create', array( $this, 'fail_deactivation_insert' ) );
		$this->assertCount( 2, $subscriber->migrate_activity() );
		$this->assertCount( 2, $this->events( $subscriber ) );
	}

	/**
	 * Simulate a datastore insert failure for one event type.
	 *
	 * @param \Hizzle\Noptin\Emails\Logs\Log $log Pending log.
	 * @throws \Hizzle\Store\Store_Exception For the isolated failure fixture.
	 */
	public function fail_deactivation_insert( $log ) {
		if ( 'subscriber_deactivated' === $log->get( 'activity' ) ) {
			throw new \Hizzle\Store\Store_Exception( 'test_log_insert_failed', 'Simulated insert failure.' );
		}
	}

	/**
	 * Read historical database encodings used by old subscriber activity storage.
	 *
	 * @dataProvider legacy_activity_encodings
	 * @param string $encoding Stored representation to exercise.
	 */
	public function test_legacy_storage_encodings_are_migrated_without_rewriting_source( $encoding ) {
		global $wpdb;
		$activity = array(
			array( 'time' => 1704153600, 'content' => 'Confirmed email address' ),
			array( 'time' => 1704240000, 'content' => 'Unsubscribed from the newsletter' ),
		);
		$json = wp_json_encode( $activity );
		$raw = 'serialized-array' === $encoding ? serialize( $activity ) : ( 'serialized-json' === $encoding ? serialize( $json ) : $json );
		$subscriber = $this->subscriber( 'unsubscribed' );
		$table = $subscriber->get_collection()->get_db_table_name();
		$this->assertSame( 1, $wpdb->update( $table, array( 'activity' => $raw ), array( 'id' => $subscriber->get_id() ) ) );
		$subscriber->get_collection()->clear_cache( $subscriber );
		$subscriber = noptin_get_subscriber( $subscriber->get_id() );
		$this->assertSame( $activity, $subscriber->get_activity() );
		$ids = $subscriber->migrate_activity();
		$this->assertCount( 2, $ids );
		$this->assertSame( array(
			array( 'subscriber_activated', 1704153600 ),
			array( 'subscriber_deactivated', 1704240000 ),
		), $this->events( $subscriber ) );
		$this->assertSame( $raw, $wpdb->get_var( $wpdb->prepare( 'SELECT activity FROM %i WHERE id = %d', $table, $subscriber->get_id() ) ) );
		$this->assertSame( $ids, noptin_get_subscriber( $subscriber->get_id() )->migrate_activity() );
	}

	/**
	 * Supported historical database representations, including the site's serialized activity.
	 *
	 * @return array Named encoding cases.
	 */
	public static function legacy_activity_encodings() {
		return array(
			'plain JSON' => array( 'json' ),
			'serialized JSON' => array( 'serialized-json' ),
			'serialized array' => array( 'serialized-array' ),
		);
	}

	/** Corrupt top-level activity cannot invent lifecycle events or destroy the original payload. */
	public function test_corrupt_activity_payload_is_preserved() {
		global $wpdb;
		foreach ( array( 'subscribed', 'pending' ) as $status ) {
			$subscriber = $this->subscriber( $status );
			$subscriber->set_activity( '{invalid historical JSON' );
			$this->assertFalse( is_wp_error( $subscriber->save() ) );
			$table = $subscriber->get_collection()->get_db_table_name();
			$query = $wpdb->prepare( 'SELECT activity FROM %i WHERE id = %d', $table, $subscriber->get_id() );
			$raw = $wpdb->get_var( $query );
			$this->assertCount( 'subscribed' === $status ? 1 : 0, $subscriber->migrate_activity() );
			$this->assertSame( $raw, $wpdb->get_var( $query ) );
			$this->assertCount( 'subscribed' === $status ? 1 : 0, $this->events( $subscriber ) );
		}
	}

	/** Matching campaign logs cannot be reused as campaign-independent lifecycle history. */
	public function test_campaign_log_is_not_reused_for_global_lifecycle_event() {
		$subscriber = $this->subscriber();
		$campaign_log = \Hizzle\Noptin\Emails\Logs\Main::get( 0 );
		$campaign_log->set_props( array(
			'email' => $subscriber->get_email(),
			'activity' => 'subscriber_activated',
			'campaign_id' => 321,
			'date_created' => 1704067200,
		) );
		$this->assertFalse( is_wp_error( $campaign_log->save() ) );
		$ids = $subscriber->migrate_activity();
		$this->assertCount( 1, $ids );
		$this->assertNotSame( $campaign_log->get_id(), $ids[0] );
		$this->assertSame( 0, (int) \Hizzle\Noptin\Emails\Logs\Main::get( $ids[0] )->get( 'campaign_id' ) );
		$this->assertSame( 321, (int) \Hizzle\Noptin\Emails\Logs\Main::get( $campaign_log->get_id() )->get( 'campaign_id' ) );
		$this->assertSame( $ids, noptin_get_subscriber( $subscriber->get_id() )->migrate_activity() );
		$this->assertSame( 2, (int) \Hizzle\Noptin\Emails\Logs\Main::query( array( 'email' => $subscriber->get_email() ), 'count' ) );
	}
	/** Unix instants survive site timezone conversion and repeated-hour boundaries. */
	public function test_historical_timestamps_in_non_utc_site_timezone() {
		update_option( 'timezone_string', 'America/New_York' );
		$subscriber = $this->subscriber( 'subscribed', array(
			array( 'time' => 1793509200, 'content' => 'Confirmed email address' ),
			array( 'time' => 1793512800, 'content' => 'Unsubscribed from the newsletter' ),
		) );
		$this->assertCount( 2, $subscriber->migrate_activity() );
		$this->assertSame( array(
			array( 'subscriber_activated', 1793509200 ),
			array( 'subscriber_deactivated', 1793512800 ),
		), $this->events( $subscriber ) );
		$this->assertCount( 2, $subscriber->migrate_activity() );
		$this->assertCount( 2, $this->events( $subscriber ) );
	}
}
