<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Lifecycle history follows successful persistence, independently of campaign activity. */
class Test_Subscriber_Lifecycle_Logging extends Noptin_Regression_Test_Case {
	/** Authorize explicit status changes without running external mail or scheduled tasks. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Create a subscriber using the ordinary persistence path.
	 *
	 * @param string $status Initial status.
	 * @return \Hizzle\Noptin\Subscribers\Subscriber
	 */
	private function subscriber( $status ) {
		$subscriber = noptin_get_subscriber( 0 );
		$subscriber->set_email( wp_generate_uuid4() . '@example.test' );
		$subscriber->set_status( $status );
		$this->assertFalse( is_wp_error( $subscriber->save() ) );
		return $subscriber;
	}

	/**
	 * Read only lifecycle events in insertion order.
	 *
	 * @param \Hizzle\Noptin\Subscribers\Subscriber $subscriber Subscriber to inspect.
	 * @return array Recorded lifecycle event names.
	 */
	private function events( $subscriber ) {
		$logs = \Hizzle\Noptin\Emails\Logs\Main::query( array(
			'email' => $subscriber->get_email(),
			'activity' => array( 'subscriber_activated', 'subscriber_deactivated' ),
			'per_page' => 100,
			'orderby' => 'id',
			'order' => 'ASC',
		) );
		$events = array();
		foreach ( $logs as $log ) {
			$this->assertSame( 0, (int) $log->get( 'campaign_id' ) );
			$this->assertGreaterThanOrEqual( time() - 30, $log->get( 'date_created' )->getTimestamp() );
			$events[] = $log->get( 'activity' );
		}
		return $events;
	}

	/** Only creation in the subscribed state contributes an activation. */
	public function test_creation_logs_only_subscribed_records() {
		foreach ( array_keys( noptin_get_subscriber_statuses() ) as $status ) {
			$subscriber = $this->subscriber( $status );
			$this->assertSame( 'subscribed' === $status ? array( 'subscriber_activated' ) : array(), $this->events( $subscriber ), $status );
			$this->assertSame( array(), $subscriber->get_activity() );
		}
	}

	/** All boundaries into or out of subscribed are represented, including bounce/block. */
	public function test_every_active_status_boundary_and_resubscription() {
		foreach ( array_keys( noptin_get_subscriber_statuses() ) as $status ) {
			if ( 'subscribed' === $status ) continue;
			$subscriber = $this->subscriber( 'subscribed' );
			$subscriber->set_status( $status );
			$this->assertFalse( is_wp_error( $subscriber->save() ) );
			$subscriber->set_status( 'subscribed' );
			$this->assertFalse( is_wp_error( $subscriber->save() ) );
			$this->assertSame( array( 'subscriber_activated', 'subscriber_deactivated', 'subscriber_activated' ), $this->events( $subscriber ), $status );
		}
	}

	/** Confirmation activates once; repeated confirmations and ordinary saves add nothing. */
	public function test_confirmation_is_one_activation_and_preserves_legacy_data() {
		foreach ( array( 'pending', 'unsubscribed' ) as $status ) {
			$subscriber = $this->subscriber( $status );
			$legacy = array( array( 'time' => 1704067200, 'content' => 'Existing legacy activity' ) );
			$subscriber->set_activity( $legacy );
			$subscriber->save();
			$subscriber->set_confirmed( true );
			$this->assertSame( array(), $this->events( $subscriber ) );
			$this->assertFalse( is_wp_error( $subscriber->save() ) );
			$subscriber->set_confirmed( true );
			$subscriber->set_first_name( 'Changed' );
			$subscriber->save();
			$subscriber->save();
			$this->assertSame( array( 'subscriber_activated' ), $this->events( $subscriber ) );
			$this->assertSame( $legacy, noptin_get_subscriber( $subscriber->get_id() )->get_activity() );
		}
	}

	/** Unsaved edits, restored drafts, and inactive-to-inactive transitions do not log. */
	public function test_only_the_final_persisted_status_counts() {
		$subscriber = $this->subscriber( 'pending' );
		$subscriber->set_status( 'subscribed' );
		$this->assertSame( array(), $this->events( $subscriber ) );
		$subscriber->set_status( 'pending' );
		$subscriber->save();
		$subscriber->set_status( 'inactive' );
		$subscriber->save();
		$this->assertSame( array(), $this->events( $subscriber ) );
		$subscriber = $this->subscriber( 'subscribed' );
		$subscriber->set_status( 'blocked' );
		$subscriber->set_status( 'subscribed' );
		$subscriber->save();
		$this->assertSame( array( 'subscriber_activated' ), $this->events( $subscriber ) );
	}

	/** Database failures do not log; retry logs one activation and cleans up scoped hooks. */
	public function test_failed_write_and_retry() {
		$subscriber = $this->subscriber( 'pending' );
		$subscriber->set_status( 'subscribed' );
		add_action( 'noptin_subscriber_before_save_custom', array( $this, 'fail_write' ) );
		$result = $subscriber->save();
		remove_action( 'noptin_subscriber_before_save_custom', array( $this, 'fail_write' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'pending', noptin_get_subscriber( $subscriber->get_id() )->get_status() );
		$this->assertSame( array(), $this->events( $subscriber ) );
		$this->assertFalse( is_wp_error( $subscriber->save() ) );
		$this->assertSame( array( 'subscriber_activated' ), $this->events( $subscriber ) );
	}

	/** Invalid new records and failed inserts cannot produce an activation. */
	public function test_failed_creation() {
		$subscriber = noptin_get_subscriber( 0 );
		$subscriber->set_status( 'subscribed' );
		$this->assertWPError( $subscriber->save() );
		$subscriber->set_email( wp_generate_uuid4() . '@example.test' );
		add_action( 'noptin_subscriber_before_create', array( $this, 'fail_write' ) );
		$this->assertWPError( $subscriber->save() );
		remove_action( 'noptin_subscriber_before_create', array( $this, 'fail_write' ) );
		$this->assertSame( array(), $this->events( $subscriber ) );
		$this->assertFalse( is_wp_error( $subscriber->save() ) );
		$this->assertSame( array( 'subscriber_activated' ), $this->events( $subscriber ) );
	}

	/**
	 * Simulate a datastore error before the subscriber write.
	 *
	 * @throws \Hizzle\Store\Store_Exception Always for this isolated fixture.
	 */
	public function fail_write() {
		throw new \Hizzle\Store\Store_Exception( 'lifecycle_test_failed_write', 'Isolated write failure.' );
	}

	/** A created hook can save again and change status without losing either event. */
	public function test_reentrant_creation_and_update_hooks() {
		add_action( 'noptin_subscriber_created', array( $this, 'deactivate_created_subscriber' ) );
		$subscriber = $this->subscriber( 'subscribed' );
		remove_action( 'noptin_subscriber_created', array( $this, 'deactivate_created_subscriber' ) );
		$this->assertSame( array( 'subscriber_activated', 'subscriber_deactivated' ), $this->events( $subscriber ) );
		$subscriber = $this->subscriber( 'pending' );
		add_action( 'noptin_subscriber_updated', array( $this, 'deactivate_created_subscriber' ) );
		$subscriber->set_status( 'subscribed' );
		$subscriber->save();
		remove_action( 'noptin_subscriber_updated', array( $this, 'deactivate_created_subscriber' ) );
		$this->assertSame( array( 'subscriber_activated', 'subscriber_deactivated' ), $this->events( $subscriber ) );
	}

	/**
	 * Cause a second persisted status change from inside a lifecycle hook.
	 *
	 * @param \Hizzle\Noptin\Subscribers\Subscriber $subscriber Saved fixture.
	 */
	public function deactivate_created_subscriber( $subscriber ) {
		if ( 'subscribed' === $subscriber->get_status() ) {
			$subscriber->set_status( 'unsubscribed' );
			$subscriber->save();
		}
	}

	/** Suppressing general change notifications does not suppress lifecycle history. */
	public function test_quiet_saves_and_unrelated_saves() {
		$subscriber = $this->subscriber( 'pending' );
		add_filter( 'noptin_subscriber_should_fire_has_changes_hook', '__return_false', PHP_INT_MAX );
		$subscriber->set_status( 'subscribed' );
		$subscriber->save();
		remove_filter( 'noptin_subscriber_should_fire_has_changes_hook', '__return_false', PHP_INT_MAX );
		$subscriber->set_first_name( 'Still active' );
		$subscriber->save();
		$this->assertSame( array( 'subscriber_activated' ), $this->events( $subscriber ) );
	}

	/** Existing blocked-record permissions cannot generate an activation for rejected edits. */
	public function test_rejected_unblock_does_not_log() {
		$subscriber = $this->subscriber( 'blocked' );
		wp_set_current_user( 0 );
		$subscriber->set_status( 'subscribed' );
		$this->assertFalse( is_wp_error( $subscriber->save() ) );
		$this->assertSame( 'blocked', noptin_get_subscriber( $subscriber->get_id() )->get_status() );
		$this->assertSame( array(), $this->events( $subscriber ) );
	}

	/** Campaign unsubscribe events remain distinct from global lifecycle transitions. */
	public function test_campaign_unsubscribe_and_import_context() {
		$subscriber = $this->subscriber( 'subscribed' );
		$campaign = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		unsubscribe_noptin_subscriber( $subscriber->get_email(), $campaign );
		$this->assertSame( array( 'subscriber_activated', 'subscriber_deactivated' ), $this->events( $subscriber ) );
		$this->assertSame( 1, (int) \Hizzle\Noptin\Emails\Logs\Main::query( array( 'email' => $subscriber->get_email(), 'campaign_id' => $campaign, 'activity' => 'unsubscribe' ), 'count' ) );
		$previous = $GLOBALS['noptin_subscribers_batch_action'] ?? null;
		$GLOBALS['noptin_subscribers_batch_action'] = 'import';
		try {
			$imported = $this->subscriber( 'subscribed' );
			$this->assertSame( array( 'subscriber_activated' ), $this->events( $imported ) );
		} finally {
			if ( null === $previous ) unset( $GLOBALS['noptin_subscribers_batch_action'] );
			else $GLOBALS['noptin_subscribers_batch_action'] = $previous;
		}
	}

	/** A reentrant confirmation save updates metadata without duplicating activation. */
	public function test_confirmation_hook_resaves_once() {
		$subscriber = $this->subscriber( 'pending' );
		add_action( 'noptin_subscriber_status_set_to_subscribed', array( $this, 'save_confirmed_name' ), 30 );
		$subscriber->set_confirmed( true );
		$subscriber->save();
		$this->assertSame( array( 'subscriber_activated' ), $this->events( $subscriber ) );
	}

	/**
	 * Simulate an integration saving another field from a status-transition hook.
	 *
	 * @param \Hizzle\Noptin\Subscribers\Subscriber $subscriber Confirmed fixture.
	 */
	public function save_confirmed_name( $subscriber ) {
		$subscriber->set_first_name( 'Confirmed' );
		$subscriber->save();
	}

	/** REST create and update routes share the lifecycle persistence behavior. */
	public function test_rest_creation_and_status_changes() {
		$email = wp_generate_uuid4() . '@example.test';
		$request = new WP_REST_Request( 'POST', '/noptin/v1/subscribers' );
		$request->set_param( 'email', $email );
		$request->set_param( 'status', 'subscribed' );
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status() );
		$subscriber = noptin_get_subscriber( $email );
		$this->assertSame( array( 'subscriber_activated' ), $this->events( $subscriber ) );
		$request = new WP_REST_Request( 'POST', '/noptin/v1/subscribers/' . $subscriber->get_id() );
		$request->set_param( 'status', 'bounced' );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'subscriber_activated', 'subscriber_deactivated' ), $this->events( $subscriber ) );
	}
}
