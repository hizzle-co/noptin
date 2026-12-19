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
		// These fixtures represent pre-lifecycle data or explicitly seed their own event rows.
		noptin()->db()->delete_where( array( 'email' => $subscriber->get_email(), 'activity' => 'subscriber_activated' ), 'email_logs' );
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
			'date_scheduled' => $time - 101,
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
		$this->assertSame( array( 'log:' . $click->get_id(), 'run:' . $task->get_id() . ':' . $task->get_id(), 'log:' . $log->get_id() ), array_column( $rows, 'id' ) );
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

	/** Child run cards link to the recorded root and carry only the selected task output. */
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
		$this->assertSame( 'run:' . $root->get_id() . ':' . $task->get_id(), $rows[0]['id'] );
		$this->assertSame( 'Automation failed', $rows[0]['title'] );
		$this->assertStringContainsString( '/runs/123/' . $root->get_id(), rawurldecode( $rows[0]['action']['href'] ) );
		$this->assertArrayNotHasKey( 'details', $rows[0] );
		$this->assertSame( 'card', $rows[0]['variant'] );
		$this->assertSame( 'Failed', $rows[0]['status'] );
		$this->assertSame( array( 'task started', 'Error: <script>alert(1)</script>' ), $rows[0]['logs'] );
	}

	/** Pending work is labelled as scheduled, and its future execution time is explicit. */
	public function test_pending_task_schedule_is_not_reported_as_execution() {
		$subscriber = $this->subscriber();
		$task = $this->task( $subscriber->get_email(), 'pending', 1704067200, array( 'date_scheduled' => time() + DAY_IN_SECONDS ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Automation scheduled', $rows[0]['title'] );
		$this->assertStringContainsString( 'Scheduled for', $rows[0]['description']['rendered'] );
		$this->assertSame( $task->get_date_scheduled()->getTimestamp(), strtotime( $rows[0]['dateTime'] ) );
		$this->assertSame( 'Automation created', $rows[1]['title'] );
		$this->assertArrayNotHasKey( 'logs', $rows[1] );
		$this->assertSame( 1704067100, strtotime( $rows[1]['dateTime'] ) );
	}

	/** Manual tasks have no promised execution date until they are released. */
	public function test_waiting_task_does_not_claim_a_schedule() {
		$subscriber = $this->subscriber();
		$this->task( $subscriber->get_email(), 'manual', 1704067200 );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( 'Automation waiting', $rows[0]['title'] );
		$this->assertStringNotContainsString( 'Scheduled for', $rows[0]['description']['rendered'] ?? '' );
	}

	/** Delayed summaries keep their start and actual latest outcome dates. */
	public function test_historical_delayed_task_dates_and_statuses() {
		foreach ( array( 'complete' => 'Automation completed', 'failed' => 'Automation failed', 'canceled' => 'Automation canceled' ) as $status => $title ) {
			$subscriber = $this->subscriber();
			$task = $this->task( $subscriber->get_email(), $status, 1704240000, array( 'date_created' => 1704067200, 'date_scheduled' => 1704153600 ) );
			$rows = $this->timeline( $subscriber );
			$key = 'run:' . $task->get_id() . ':' . $task->get_id();
			$this->assertSame( array( $key . ':latest', $key . ':created' ), array_column( $rows, 'id' ) );
			$this->assertSame( array( $title, 'Automation created' ), array_column( $rows, 'title' ) );
			$this->assertSame( array( 1704240000, 1704067200 ), array_map( 'strtotime', array_column( $rows, 'dateTime' ) ) );
		}
	}

	/** Delayed running summaries show start and latest activity; immediate runs collapse. */
	public function test_running_and_unscheduled_task_dates() {
		$subscriber = $this->subscriber();
		$task = $this->task( $subscriber->get_email(), 'running', 1704240000, array( 'date_created' => 1704067200, 'date_scheduled' => 1704153600 ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Automation running', $rows[0]['title'] );
		$this->assertSame( 1704240000, strtotime( $rows[0]['dateTime'] ) );
		$this->assertSame( 1704067200, strtotime( $rows[1]['dateTime'] ) );
		$task->set_status( 'complete' );
		$task->set_date_scheduled( 1704067100 );
		$task->save();
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Automation completed', $rows[0]['title'] );
		$this->assertSame( $task->get_date_modified()->getTimestamp(), strtotime( $rows[0]['dateTime'] ) );
	}

	/** Sequence actions and delivery tasks both appear without requiring the add-on to be active. */
	public function test_sequence_actions_and_delivery_tasks() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		foreach ( array( 'add_to_sequence', 'remove_from_sequence', 'remove_from_all_sequences' ) as $index => $action ) {
			$this->task( $email, 'complete', 1704067200 + $index, array( 'metadata' => array( 'action_id' => $action ) ) );
		}
		$sequence_id = self::factory()->post->create( array( 'post_title' => 'Welcome course' ) );
		$this->task( $email, 'canceled', 1704153600, array(
			'hook' => 'noptin_send_sequence_email',
			'primary_id' => $sequence_id,
			'metadata' => array( 'logs' => array( array( 'message' => 'Canceled by automation rule trigger' ) ) ),
		) );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( array( 'Sequence email canceled', 'Left all sequences', 'Left sequence', 'Joined sequence' ), array_column( $rows, 'title' ) );
		$this->assertStringContainsString( 'Welcome course', $rows[0]['description']['rendered'] );
		$this->assertStringNotContainsString( 'View run', $rows[0]['description']['rendered'] );
		$this->assertStringContainsString( 'Canceled by automation rule trigger', $rows[0]['details']['rendered'] );
	}

	/** Select before limiting using displayed dates, including old tasks with upcoming schedules. */
	public function test_task_limit_uses_displayed_dates() {
		$subscriber = $this->subscriber();
		$old = $this->task( $subscriber->get_email(), 'pending', 1704067200, array( 'date_scheduled' => time() + DAY_IN_SECONDS ) );
		for ( $i = 0; $i < 100; ++$i ) {
			$this->task( $subscriber->get_email(), 'complete', 1704153600 + $i );
		}
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 100, $rows );
		$this->assertSame( 'run:' . $old->get_id() . ':' . $old->get_id() . ':latest', $rows[0]['id'] );
	}

	/** Immediate root/action pairs collapse, while longer trees never produce per-step entries. */
	public function test_run_tree_is_summarized_before_limiting_steps() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		$root = $this->task( $email, 'complete', 1704067200 );
		$last = $this->task( $email, 'complete', 1704067201, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id() ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 1, $rows );
		$this->assertSame( 1704067201, strtotime( $rows[0]['dateTime'] ) );
		for ( $i = 0; $i < 125; ++$i ) {
			$last = $this->task( $email, 'complete', 1704153600 + $i, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $last->get_id() ) );
		}
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 1704153724, 1704067100 ), array_map( 'strtotime', array_column( $rows, 'dateTime' ) ) );
		$this->assertStringContainsString( '/runs/123/' . $root->get_id(), rawurldecode( $rows[0]['action']['href'] ) );
	}

	/** Subscriber iterations in a non-root loop have their own dates, states, and identities. */
	public function test_non_root_subscriber_loop_scopes_are_isolated() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		$root = $this->task( 'site-admin@example.test', 'failed', 1704067200 );
		$loop = $this->task( 'site-admin@example.test', 'complete', 1704067300, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id(), 'metadata' => array( 'action_id' => 'loop' ) ) );
		$first = $this->task( $email, 'complete', 1704153600, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $loop->get_id(), 'metadata' => array( 'iteration' => array( 'ordinal' => 1, 'label' => 'Private iteration label' ) ) ) );
		$next = time() + DAY_IN_SECONDS;
		$this->task( $email, 'pending', 1704153700, array( 'date_scheduled' => $next, 'parent_id' => $root->get_id(), 'history_parent_id' => $first->get_id() ) );
		$this->task( 'another-subscriber@example.test', 'failed', time(), array( 'parent_id' => $root->get_id(), 'history_parent_id' => $loop->get_id(), 'metadata' => array( 'iteration' => array( 'ordinal' => 2 ) ) ) );
		$second = $this->task( $email, 'failed', 1704240000, array( 'date_scheduled' => 1704230000, 'date_created' => 1704200000, 'parent_id' => $root->get_id(), 'history_parent_id' => $loop->get_id(), 'metadata' => array( 'iteration' => array( 'ordinal' => 3 ) ) ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 4, $rows );
		$this->assertSame( 'run:' . $root->get_id() . ':' . $first->get_id() . ':latest', $rows[0]['id'] );
		$this->assertSame( 'Automation scheduled', $rows[0]['title'] );
		$this->assertSame( $next, strtotime( $rows[0]['dateTime'] ) );
		$this->assertSame( array( $next, 1704240000, 1704200000, 1704153500 ), array_map( 'strtotime', array_column( $rows, 'dateTime' ) ) );
		$this->assertSame( 'run:' . $root->get_id() . ':' . $second->get_id() . ':latest', $rows[1]['id'] );
		$this->assertStringContainsString( '/runs/123/' . $root->get_id(), rawurldecode( $rows[0]['action']['href'] ) );
		$this->assertStringNotContainsString( 'Private iteration label', wp_json_encode( $rows ) );
	}

	/** Nested loop ancestry is followed through tasks outside the subscriber's own subject scope. */
	public function test_nested_subscriber_iteration_uses_its_own_entry() {
		$subscriber = $this->subscriber();
		$root = $this->task( 'site@example.test', 'running', 1704067200 );
		$outer = $this->task( 'other@example.test', 'complete', 1704153600, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id(), 'metadata' => array( 'iteration' => array( 'ordinal' => 1 ) ) ) );
		$loop = $this->task( 'other@example.test', 'complete', 1704153700, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $outer->get_id(), 'metadata' => array( 'action_id' => 'loop' ) ) );
		$entry = $this->task( $subscriber->get_email(), 'complete', 1704240000, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $loop->get_id(), 'metadata' => array( 'iteration' => array( 'ordinal' => 1 ) ) ) );
		$this->task( $subscriber->get_email(), 'failed', 1704326400, array( 'date_created' => 1704240100, 'date_scheduled' => 1704300000, 'parent_id' => $root->get_id(), 'history_parent_id' => $entry->get_id() ) );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( array( 'Automation failed', 'Automation created' ), array_column( $rows, 'title' ) );
		$this->assertSame( array( 1704326400, 1704239900 ), array_map( 'strtotime', array_column( $rows, 'dateTime' ) ) );
		$this->assertSame( 'run:' . $root->get_id() . ':' . $entry->get_id() . ':created', $rows[1]['id'] );
	}

	/** The next pending execution wins over later pending steps and completed siblings. */
	public function test_next_pending_and_running_status_precedence() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		$root = $this->task( $email, 'complete', 1704067200 );
		$next = time() + DAY_IN_SECONDS;
		$first = $this->task( $email, 'pending', 1704153600, array( 'date_scheduled' => $next, 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id() ) );
		$this->task( $email, 'pending', 1704153700, array( 'date_scheduled' => $next + DAY_IN_SECONDS, 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id() ) );
		$this->task( $email, 'complete', 1704240000, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id() ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 2, $rows );
		$this->assertSame( $next, strtotime( $rows[0]['dateTime'] ) );
		$this->assertSame( 'Automation scheduled', $rows[0]['title'] );
		$first->set_status( 'running' );
		$first->save();
		$rows = $this->timeline( $subscriber );
		$this->assertSame( 'Automation running', $rows[0]['title'] );
		$this->assertSame( $first->get_date_modified()->getTimestamp(), strtotime( $rows[0]['dateTime'] ) );
	}

	/** A successful retry resolves an earlier failure within the same subscriber iteration. */
	public function test_retry_chain_summary_matches_run_history_status() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		$root = $this->task( $email, 'complete', 1704067200 );
		$failed = $this->task( $email, 'failed', 1704153600, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id() ) );
		$retry = $this->task( $email, 'complete', 1704240000, array( 'date_created' => 1704153700, 'date_scheduled' => 1704200000, 'parent_id' => $root->get_id(), 'history_parent_id' => $failed->get_id(), 'retry_of' => $failed->get_id() ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Automation completed', $rows[0]['title'] );
		$this->assertSame( 1704240000, strtotime( $rows[0]['dateTime'] ) );
		$this->assertSame( \Hizzle\Noptin\Tasks\Run_History::get_status( $root ), 'complete' );
	}

	/** A failure remains visible even when the most recently completed sibling succeeded. */
	public function test_terminal_status_is_aggregated_independently_of_latest_date() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		$root = $this->task( $email, 'complete', 1704067200 );
		$this->task( $email, 'failed', 1704153600, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id() ) );
		$this->task( $email, 'complete', 1704240000, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id() ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Automation failed', $rows[0]['title'] );
		$this->assertSame( 1704240000, strtotime( $rows[0]['dateTime'] ) );
	}

	/** Legacy loop arguments identify the subscriber even when the task indexed the trigger. */
	public function test_legacy_subscriber_loop_scope_is_verified_from_arguments() {
		$subscriber = $this->subscriber();
		$other = $this->subscriber();
		$email = $subscriber->get_email();
		$root = $this->task( 'site@example.test', 'complete', 1704067200 );
		$args = array( 'provided_collections' => array( array( 'type' => 'subscribers', 'item' => $subscriber->get_id() ) ) );
		$entry = $this->task( 'site@example.test', 'complete', 1704153600, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $root->get_id(), 'args' => $args, 'metadata' => array( 'iteration' => array( 'ordinal' => 1 ) ) ) );
		$this->task( 'site@example.test', 'complete', 1704153700, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $entry->get_id(), 'args' => $args ) );
		// A nested loop's innermost subscriber wins, even if the trigger or outer scope matches.
		$args['provided_collections'][] = array( 'type' => 'subscribers', 'item' => (string) $other->get_id() );
		$this->task( $email, 'failed', 1704240000, array( 'parent_id' => $root->get_id(), 'history_parent_id' => $entry->get_id(), 'args' => $args, 'metadata' => array( 'iteration' => array( 'ordinal' => 2 ) ) ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'run:' . $root->get_id() . ':' . $entry->get_id(), $rows[0]['id'] );
		$this->assertSame( 'Automation completed', $rows[0]['title'] );
		$this->assertSame( 1704153700, strtotime( $rows[0]['dateTime'] ) );
		$rows = $this->timeline( $other );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Automation failed', $rows[0]['title'] );
		$this->assertStringNotContainsString( 'provided_collections', wp_json_encode( $rows ) );
	}

	/** Arguments and metadata can associate a task without changing its operational subject. */
	public function test_email_matches_in_arguments_and_metadata_are_verified() {
		$subscriber = $this->subscriber();
		$email = $subscriber->get_email();
		$args = $this->task( 'trigger@example.test', 'complete', 1704067200, array( 'args' => array( 'recipients' => array( strtoupper( $email ) => 'Subscriber' ) ) ) );
		$meta = $this->task( 'trigger@example.test', 'failed', 1704153600, array( 'metadata' => array( 'logs' => array( array( 'message' => 'Delivery failed for <' . $email . '>.' ) ) ) ) );
		$this->task( 'trigger@example.test', 'failed', 1704240000, array( 'args' => array( 'email' => 'prefix' . $email ) ) );
		$this->task( 'trigger@example.test', 'failed', 1704240000, array( 'metadata' => array( 'email' => $email . '.invalid' ) ) );
		$rows = $this->timeline( $subscriber );
		$this->assertSame( array( 'run:' . $meta->get_id() . ':' . $meta->get_id(), 'run:' . $args->get_id() . ':' . $args->get_id() ), array_column( $rows, 'id' ) );
		$this->assertSame( array( 'Automation failed', 'Automation completed' ), array_column( $rows, 'title' ) );
		$this->assertSame( 'trigger@example.test', \Hizzle\Noptin\Tasks\Main::get( $args->get_id() )->get_subject() );
		$this->assertArrayNotHasKey( 'details', $rows[0] );
	}

	/** Explicit nested subscriber attribution wins over an incidental email in arguments or logs. */
	public function test_email_matches_do_not_override_another_subscriber_loop() {
		$subscriber = $this->subscriber();
		$other = $this->subscriber();
		$this->task( 'trigger@example.test', 'failed', 1704067200, array(
			'args' => array( 'provided_collections' => array( array( 'type' => 'subscribers', 'item' => $other->get_id() ) ), 'trigger_email' => $subscriber->get_email() ),
			'metadata' => array( 'logs' => array( array( 'message' => 'Triggered by ' . $subscriber->get_email() ) ) ),
		) );
		$this->assertSame( array(), $this->timeline( $subscriber ) );
		$this->assertCount( 1, $this->timeline( $other ) );
	}

	/** LIKE wildcards within valid email addresses must stay literal during candidate lookup. */
	public function test_email_lookup_escapes_sql_wildcards() {
		$id = add_noptin_subscriber( array( 'email' => 'scope_%+test@example.test', 'status' => 'subscribed' ) );
		$subscriber = noptin_get_subscriber( $id );
		// These fixtures represent pre-lifecycle data or explicitly seed their own event rows.
		noptin()->db()->delete_where( array( 'email' => $subscriber->get_email(), 'activity' => 'subscriber_activated' ), 'email_logs' );
		$match = $this->task( 'trigger@example.test', 'complete', 1704067200, array( 'args' => array( 'email' => $subscriber->get_email() ) ) );
		$this->task( 'trigger@example.test', 'failed', 1704153600, array( 'args' => array( 'email' => 'scope_AB+test@example.test' ) ) );
		$rows = $this->timeline( $subscriber );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'run:' . $match->get_id() . ':' . $match->get_id(), $rows[0]['id'] );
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
		$this->assertSame( 'run:' . $task->get_id() . ':' . $task->get_id(), $rows[0]['id'] );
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
			$expected[] = 'run:' . $task->get_id() . ':' . $task->get_id();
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
