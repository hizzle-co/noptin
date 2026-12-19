<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Recipient dashboards use exact email history without requiring a subscriber record. */
class Test_Email_Overview extends Noptin_Regression_Test_Case {
	/** Run as an administrator without executing fixture tasks. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_actions( 'noptin_tasks_ensure_cron_scheduled' );
	}

	/**
	 * Store an event without sending mail or invoking tracking hooks.
	 *
	 * @param string $email Recipient email.
	 * @param string $activity Recorded activity.
	 * @param string $info Transport result or tracking information.
	 * @return int Stored log ID.
	 */
	private function log( $email, $activity, $info = '' ) {
		$log = \Hizzle\Noptin\Emails\Logs\Main::get( 0 );
		$log->set_props( array( 'email' => $email, 'activity' => $activity, 'activity_info' => $info, 'campaign_id' => 0, 'date_created' => 1704067200 ) );
		$id = $log->save();
		$this->assertFalse( is_wp_error( $id ) );
		return (int) $id;
	}

	/** Non-subscribers retain real events, failed-send history, and tasks without PHP summary queries. */
	public function test_non_subscriber_history_is_exactly_scoped() {
		$email = 'recipient+scope-' . wp_generate_uuid4() . '@example.test';
		$this->log( $email, 'send', '1' );
		$failed = $this->log( $email, 'send', '0' );
		$this->log( $email, 'open' );
		$this->log( $email, 'open' );
		$this->log( $email, 'click', 'https://example.test/article' );
		$other = $this->log( 'other-' . $email, 'send', '1' );
		$task = \Hizzle\Noptin\Tasks\Main::get( 0 );
		$task->set_props( array(
			'hook' => 'noptin_send_sequence_email', 'subject' => $email,
			'status' => 'complete', 'date_created' => 1704067200,
			'date_modified' => 1704067201, 'date_scheduled' => 1704067200,
		) );
		$this->assertFalse( is_wp_error( $task->save() ) );
		$run = \Hizzle\Noptin\Tasks\Main::get( 0 );
		$run->set_props( array(
			'hook' => \Hizzle\Noptin\Tasks\Run_History::HOOK, 'subject' => $email,
			'primary_id' => 123, 'status' => 'complete', 'date_created' => 1704067200,
			'date_modified' => 1704067201, 'date_scheduled' => 1704067199,
			'args' => array( 'private_argument' => 'do-not-expose-inputs' ),
		) );
		$this->assertFalse( is_wp_error( $run->save() ) );
		$data = \Hizzle\Noptin\Dashboard\Main::get_email_overview( $email );
		$this->assertSame( $email, $data['address'] );
		$this->assertNotEmpty( $data['avatar_url'] );
		$this->assertArrayNotHasKey( 'summary', $data );
		$this->assertArrayNotHasKey( 'subscription', $data );
		$this->assertArrayNotHasKey( 'summary_error', $data );
		$this->assertArrayNotHasKey( 'timeline_error', $data );
		$ids = array_column( $data['timeline'], 'id' );
		$this->assertContains( 'log:' . $failed, $ids );
		$this->assertContains( 'task:' . $task->get_id(), $ids );
		$this->assertNotContains( 'log:' . $other, $ids );
		$this->assertContains( 'run:' . $run->get_id() . ':' . $run->get_id(), $ids );
		$this->assertStringNotContainsString( 'do-not-expose-inputs', wp_json_encode( $data ) );
		$this->assertFalse( noptin_get_subscriber( $email )->exists() );
	}

	/** Existing object callers and ID callers receive the same history as an email caller. */
	public function test_subscriber_objects_ids_and_emails_are_compatible() {
		$email = wp_generate_uuid4() . '@example.test';
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
		$this->log( $email, 'send', '1' );
		$expected = \Hizzle\Noptin\Subscribers\Activity_Timeline::get( $email );
		$this->assertNotEmpty( $expected );
		$this->assertSame( $expected, \Hizzle\Noptin\Subscribers\Activity_Timeline::get( (int) $id ) );
		$this->assertSame( $expected, \Hizzle\Noptin\Subscribers\Activity_Timeline::get( noptin_get_subscriber( $id ) ) );
		$subscriber = noptin_get_subscriber( $id );
		$subscriber->set_status( 'pending' );
		$subscriber->set_name( 'Alex Morgan' );
		$subscriber->set_date_created( 1704067200 );
		$subscriber->save();
		$data = \Hizzle\Noptin\Dashboard\Main::get_email_overview( $email );
		$this->assertSame( 'pending', $data['subscription']['status'] );
		$this->assertSame( 'Alex Morgan', $data['subscription']['name'] );
		$this->assertNotEmpty( $data['avatar_url'] );
		parse_str( wp_parse_url( $data['subscription']['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( 'noptin-subscribers', $query['page'] );
		$this->assertSame( '/noptin/subscribers/' . $id, $query['hizzlewp_path'] );
		$this->assertSame( wp_date( get_option( 'date_format' ), 1704067200 ), $data['subscription']['joined'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$restricted = \Hizzle\Noptin\Dashboard\Main::get_email_overview( $email );
		$this->assertArrayNotHasKey( 'url', $restricted['subscription'] );
	}

	/** Invalid identifiers never fall back to another record; an unknown address has empty history. */
	public function test_invalid_and_empty_history() {
		foreach ( array( 0, -1, array(), new stdClass(), 'not-an-email', 'a@example.test,other@example.test' ) as $invalid ) {
			$this->assertSame( array(), \Hizzle\Noptin\Subscribers\Activity_Timeline::get( $invalid ) );
		}
		$this->assertSame( array(), \Hizzle\Noptin\Dashboard\Main::get_email_overview( 'invalid' ) );
		$data = \Hizzle\Noptin\Dashboard\Main::get_email_overview( wp_generate_uuid4() . '@example.test' );
		$this->assertArrayNotHasKey( 'summary', $data );
		$this->assertArrayNotHasKey( 'subscription', $data );
		$this->assertSame( array(), $data['timeline'] );
	}

	/** Email callers must retain the existing task-log permission boundary. */
	public function test_email_timeline_honors_task_read_capability() {
		$email = wp_generate_uuid4() . '@example.test';
		$log = $this->log( $email, 'send', '1' );
		$task = \Hizzle\Noptin\Tasks\Main::get( 0 );
		$task->set_props( array( 'hook' => 'noptin_send_sequence_email', 'subject' => $email, 'status' => 'complete' ) );
		$task->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$rows = \Hizzle\Noptin\Subscribers\Activity_Timeline::get( $email );
		$this->assertSame( array( 'log:' . $log ), array_column( $rows, 'id' ) );
	}

	/** Preserve referring dashboard filters, and reject other admin pages or outside origins. */
	public function test_back_url_is_prepared_from_the_wordpress_referrer() {
		unset( $_REQUEST['_wp_http_referer'], $_SERVER['HTTP_REFERER'] );
		$email = wp_generate_uuid4() . '@example.test';
		$fallback = admin_url( 'admin.php?page=noptin' );
		$data = \Hizzle\Noptin\Dashboard\Main::get_email_overview( $email );
		$this->assertSame( $fallback, $data['back_url'] );
		$previous = admin_url( 'admin.php?page=noptin&noptin_campaign=42&noptin_activity=open' );
		$_SERVER['HTTP_REFERER'] = $previous;
		$data = \Hizzle\Noptin\Dashboard\Main::get_email_overview( $email );
		$this->assertSame( $previous, $data['back_url'] );
		foreach ( array( 'https://example.invalid/wp-admin/admin.php?page=noptin', admin_url( 'admin.php?page=noptin-subscribers' ), admin_url( 'edit.php?page=noptin' ), 'invalid' ) as $referrer ) {
			$_SERVER['HTTP_REFERER'] = $referrer;
			$data = \Hizzle\Noptin\Dashboard\Main::get_email_overview( $email );
			$this->assertSame( $fallback, $data['back_url'] );
		}
	}
}