<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Subscriber history comes from existing event records, never legacy activity or task arguments. */
class Test_Subscriber_Activity_Timeline extends Noptin_Regression_Test_Case {
	/** Set up a privileged caller without executing scheduled fixture tasks. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_actions( 'noptin_tasks_ensure_cron_scheduled' );
	}

	/**
	 * Create a subscriber with legacy content that the new timeline must ignore.
	 *
	 * @return \Hizzle\Noptin\Subscribers\Subscriber
	 */
	private function subscriber() {
		$id = add_noptin_subscriber( array( 'email' => wp_generate_uuid4() . '@example.test', 'status' => 'subscribed' ) );
		$subscriber = noptin_get_subscriber( $id );
		$subscriber->set_activity( array( array( 'time' => time(), 'content' => 'Legacy-only activity' ) ) );
		$subscriber->save();
		return $subscriber;
	}

	/**
	 * Insert an event without sending mail or changing subscriber status.
	 *
	 * @param string $email Subscriber email.
	 * @param string $activity Log type.
	 * @param int $time Historical event time.
	 * @param array $extra Additional record fields.
	 * @return \Hizzle\Noptin\Emails\Logs\Log
	 */
	private function log( $email, $activity, $time, $extra = array() ) {
		$log = \Hizzle\Noptin\Emails\Logs\Main::get( 0 );
		$log->set_props( array_merge( array( 'email' => $email, 'activity' => $activity, 'campaign_id' => 0, 'date_created' => $time ), $extra ) );
		$this->assertFalse( is_wp_error( $log->save() ) );
		return $log;
	}

	/**
	 * Insert a task snapshot without executing its hook.
	 *
	 * @param string $email Task subject.
	 * @param string $status Stored task status.
	 * @param int $time Task status modification time.
	 * @param array $extra Additional task fields.
	 * @return \Hizzle\Noptin\Tasks\Task
	 */
	private function task( $email, $status, $time, $extra = array() ) {
		$task = \Hizzle\Noptin\Tasks\Main::get( 0 );
		$task->set_props( array_merge( array(
			'hook' => \Hizzle\Noptin\Tasks\Run_History::HOOK,
			'subject' => $email, 'primary_id' => 123, 'status' => $status,
			'date_created' => $time - 100, 'date_modified' => $time,
			'date_scheduled' => time() + DAY_IN_SECONDS,
			'args' => array( 'private_argument' => 'never-expose-this-argument' ),
		), $extra ) );
		$this->assertFalse( is_wp_error( $task->save() ) );
		return $task;
	}

	/**
	 * Retrieve the actual callback response.
	 *
	 * @param \Hizzle\Noptin\Subscribers\Subscriber $subscriber Subscriber fixture.
	 * @return array Timeline entries.
	 */
	private function timeline( $subscriber ) {
		$rows = \Hizzle\Noptin\Subscribers\Records::activity_callback( array( 'id' => $subscriber->get_id() ) );
		$this->assertIsArray( $rows );
		return $rows;
	}

	/** The activity tab selects the new renderer; empty and nonexistent records stay empty. */
	public function test_tab_configuration_and_empty_history() {
		$tabs = \Hizzle\Noptin\Subscribers\Records::filter_subscribers_collection_record_tabs( array() );
		$this->assertSame( 'timeline', $tabs['activity']['type'] );
		$this->assertArrayNotHasKey( 'headers', $tabs['activity'] );
		$this->assertSame( 'table', $tabs['emails']['type'] );
		$subscriber = $this->subscriber();
		$this->assertSame( array(), $this->timeline( $subscriber ) );
		$this->assertSame( array(), \Hizzle\Noptin\Subscribers\Records::activity_callback( array( 'id' => 0 ) ) );
	}

	/** Merge actual sources globally, scope by email, and exclude unrelated scheduled hooks. */
	public function test_merged_source_order_and_subscriber_isolation() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		$log = $this->log( $email, 'subscriber_activated', 1704067200 );
		$task = $this->task( $email, 'complete', 1704153600 );
		$click = $this->log( $email, 'click', 1704240000, array( 'activity_info' => 'https://example.test/article' ) );
		$this->log( 'someone-else@example.test', 'send', 1704326400 );
		$this->task( 'someone-else@example.test', 'failed', 1704326400 );
		$this->task( $email, 'failed', 1704326400, array( 'hook' => 'unrelated_internal_hook' ) );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( array( 'log:' . $click->get_id(), 'task:' . $task->get_id(), 'log:' . $log->get_id() ), array_column( $rows, 'id' ) );
		$this->assertStringNotContainsString( 'Legacy-only activity', wp_json_encode( $rows ) );
		$this->assertStringNotContainsString( 'never-expose-this-argument', wp_json_encode( $rows ) );
		$this->assertStringContainsString( 'https://example.test/article', $rows[0]['description']['rendered'] );
		$this->assertArrayNotHasKey( '_timestamp', $rows[0] );
	}

	/** Success, failure, and preparation stops retain distinct labels and stored error details. */
	public function test_send_outcomes_and_error_details() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		$this->log( $email, 'send', 1704067200, array( 'activity_info' => '1' ) );
		$this->log( $email, 'send', 1704153600, array( 'activity_info' => '0', 'metadata' => array( 'error' => 'SMTP refused the message.' ) ) );
		$this->log( $email, 'send_skipped', 1704240000, array( 'metadata' => array( 'error' => 'The email is unsubscribed' ) ) );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( array( 'Email not sent', 'Email send failed', 'Email sent' ), array_column( $rows, 'title' ) );
		$this->assertSame( 'The email is unsubscribed', $rows[0]['details'] );
		$this->assertSame( 'SMTP refused the message.', $rows[1]['details'] );
		$this->assertSame( 'error', $rows[1]['tone'] );
		$this->assertSame( 'success', $rows[2]['tone'] );
	}

	/** Child tasks link to the recorded root workflow, with safely escaped log order. */
	public function test_task_run_links_and_recorded_logs() {
		$subscriber = $this->subscriber();
		$root = $this->task( 'another-subject@example.test', 'complete', 1704067200 );
		$task = $this->task( $subscriber->get_email(), 'failed', 1704153600, array(
			'primary_id' => 456, 'parent_id' => $root->get_id(),
			'metadata' => array( 'action_id' => 'unknown-historical-action', 'logs' => array(
				array( 'date' => 1704153500, 'message' => 'task started' ),
				array( 'date' => 1704153600, 'message' => 'Error: <script>alert(1)</script>' ),
			) ),
		) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'task:' . $task->get_id(), $rows[0]['id'] );
		$this->assertSame( 'Automation failed', $rows[0]['title'] );
		$this->assertStringContainsString( '/runs/123/' . $root->get_id(), rawurldecode( $rows[0]['description']['rendered'] ) );
		$this->assertStringNotContainsString( '<script>', $rows[0]['details']['rendered'] );
		$this->assertStringContainsString( "task started\nError: &lt;script&gt;alert(1)&lt;/script&gt;", $rows[0]['details']['rendered'] );
	}

	/** Pending work is labelled as scheduled, and its future execution time is explicit. */
	public function test_pending_task_schedule_is_not_reported_as_execution() {
		$subscriber = $this->subscriber();
		$this->task( $subscriber->get_email(), 'pending', 1704067200 );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( 'Automation scheduled', $rows[0]['title'] );
		$this->assertStringContainsString( 'Scheduled for', $rows[0]['description']['rendered'] );
		$this->assertSame( 1704067200, strtotime( $rows[0]['dateTime'] ) );
	}

	/** Manual tasks have no promised execution date until they are released. */
	public function test_waiting_task_does_not_claim_a_schedule() {
		$subscriber = $this->subscriber();
		$this->task( $subscriber->get_email(), 'manual', 1704067200 );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( 'Automation waiting', $rows[0]['title'] );
		$this->assertStringNotContainsString( 'Scheduled for', $rows[0]['description']['rendered'] );
	}

	/** Subscriber-only operators cannot read task logs through the subscriber endpoint. */
	public function test_task_read_permissions_are_preserved() {
		$subscriber = $this->subscriber();
		$log = $this->log( $subscriber->get_email(), 'subscriber_activated', 1704067200 );
		$task = $this->task( $subscriber->get_email(), 'failed', 1704153600 );
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user = get_user_by( 'id', $user_id );
		$user->add_cap( get_noptin_collection_capability( 'subscribers' ) );
		wp_set_current_user( $user_id );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( array( 'log:' . $log->get_id() ), array_column( $rows, 'id' ) );
		$user->add_cap( get_noptin_collection_capability( 'tasks' ) );
		wp_set_current_user( 0 );
		wp_set_current_user( $user_id );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( 'task:' . $task->get_id(), $rows[0]['id'] );
		$this->assertArrayNotHasKey( 'description', $rows[0] );
	}

	/** Pagination limits are applied to the merged chronology, not separately displayed sources. */
	public function test_recent_limit_exceeds_default_pages_and_merges_before_limiting() {
		$subscriber = $this->subscriber();
		$expected = array();
		for ( $i = 0; $i < 60; ++$i ) {
			$log = $this->log( $subscriber->get_email(), 'subscriber_activated', 1704067200 + $i * 2 );
			$task = $this->task( $subscriber->get_email(), 'complete', 1704067201 + $i * 2 );
			$expected[] = 'log:' . $log->get_id();
			$expected[] = 'task:' . $task->get_id();
		}
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 100, $rows );
		$this->assertSame( array_slice( array_reverse( $expected ), 0, 100 ), array_column( $rows, 'id' ) );
	}

	/** Labels use site dates while machine-readable timestamps preserve repeated-hour instants. */
	public function test_timezone_dates_and_day_groups() {
		update_option( 'timezone_string', 'America/New_York' );
		$subscriber = $this->subscriber();
		$this->log( $subscriber->get_email(), 'subscriber_activated', 1793509200 );
		$this->log( $subscriber->get_email(), 'subscriber_deactivated', 1793512800 );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( 1793512800, strtotime( $rows[0]['dateTime'] ) );
		$this->assertSame( 1793509200, strtotime( $rows[1]['dateTime'] ) );
		$this->assertSame( $rows[0]['group'], $rows[1]['group'] );
		$this->assertNotSame( $rows[0]['dateTime'], $rows[1]['dateTime'] );
	}

	/** The existing subscriber REST permissions also protect the new history sources. */
	public function test_rest_timeline_and_permissions() {
		$subscriber = $this->subscriber();
		$this->log( $subscriber->get_email(), 'subscriber_activated', 1704067200 );
		$request = new WP_REST_Request( 'GET', '/noptin/v1/subscribers/' . $subscriber->get_id() . '/activity' );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data() );
		$this->assertArrayHasKey( 'title', $response->get_data()[0] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}
}
