<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Dashboard warnings summarize real task records without executing them. */
class Test_Automation_Attention extends Noptin_Regression_Test_Case {

	/** Run as an administrator and keep task fixtures inert. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_actions( 'noptin_tasks_ensure_cron_scheduled' );
	}

	/**
	 * Save a snapshot without invoking its hook.
	 * @param string $status Task status.
	 * @param array $extra Overridden fields.
	 * @return int Task ID.
	 */
	private function task( $status, $extra = array() ) {
		$task = \Hizzle\Noptin\Tasks\Main::get( 0 );
		$task->set_props( array_merge( array(
			'hook' => \Hizzle\Noptin\Tasks\Run_History::HOOK,
			'primary_id' => 123, 'status' => $status,
			'date_created' => time() - 2000, 'date_modified' => time() - 1000,
			'date_scheduled' => time() - 2000,
			'args' => array( 'secret' => 'private-test-input' ),
		), $extra ) );
		$id = $task->save();
		$this->assertFalse( is_wp_error( $id ) );
		return (int) $id;
	}

	/** Read the permission-checked page-load snapshot. @return array Report response. */
	private function report() {
		$result = \Hizzle\Noptin\Dashboard\Automation_Attention::get();
		$this->assertFalse( is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}

	/** Multiple failing steps are one run, linked using the root's workflow. */
	public function test_groups_before_limiting_and_exposes_only_summary() {
		$root = $this->task( 'complete' );
		for ( $i = 0; $i < 6; ++$i ) {
			$this->task( 'failed', array( 'parent_id' => $root, 'primary_id' => 456 ) );
		}
		$second = $this->task( 'failed' );
		$data = $this->report();
		$this->assertCount( 2, $data['items'] );
		$this->assertEqualsCanonicalizing( array( $root, $second ), array_column( $data['items'], 'id' ) );
		foreach ( $data['items'] as $item ) {
			parse_str( wp_parse_url( $item['url'], PHP_URL_QUERY ), $query );
			$this->assertSame( '/runs/123/' . $item['id'], $query['hizzlewp_path'] );
			$this->assertSame( 'failed', $item['kind'] );
		}
		$this->assertStringNotContainsString( 'private-test-input', wp_json_encode( $data ) );
		$this->assertFalse( $data['has_more'] );
		for ( $i = 0; $i < 3; ++$i ) {
			$this->task( 'failed' );
		}
		$data = $this->report();
		$this->assertCount( 3, $data['items'] );
		$this->assertTrue( $data['has_more'] );
	}

	/** Successful retries and active run states suppress unresolved-failure warnings. */
	public function test_retries_and_status_precedence() {
		$root = $this->task( 'complete' );
		$failed = $this->task( 'failed', array( 'parent_id' => $root ) );
		$this->task( 'complete', array( 'parent_id' => $root, 'retry_of' => $failed ) );
		$root_retry = $this->task( 'failed' );
		$retry = $this->task( 'complete', array( 'retry_of' => $root_retry ) );
		$failed = $this->task( 'failed', array( 'parent_id' => $retry ) );
		$this->task( 'complete', array( 'parent_id' => $retry, 'retry_of' => $failed ) );
		foreach ( array( 'pending', 'running', 'manual' ) as $status ) {
			$failed = $this->task( 'failed' );
			$this->task( $status, array( 'parent_id' => $failed, 'date_modified' => time(), 'date_scheduled' => time() + HOUR_IN_SECONDS ) );
		}
		$this->assertSame( array(), $this->report()['items'] );
	}

	/** Stuck work is live; healthy, intentionally waiting, and unrelated tasks stay absent. */
	public function test_stuck_tasks_are_live_and_read_only() {
		$running = $this->task( 'running', array( 'date_modified' => time() - 30 * DAY_IN_SECONDS ) );
		$overdue = $this->task( 'pending', array( 'date_scheduled' => time() - 3 * MINUTE_IN_SECONDS ) );
		$this->task( 'pending', array( 'date_scheduled' => time() - MINUTE_IN_SECONDS ) );
		$this->task( 'pending', array( 'date_scheduled' => null ) );
		$this->task( 'pending', array( 'date_scheduled' => time() + HOUR_IN_SECONDS ) );
		$this->task( 'running', array( 'date_modified' => time() ) );
		$this->task( 'manual' );
		$this->task( 'canceled' );
		$this->task( 'failed', array( 'hook' => 'another_hook' ) );
		$this->task( 'failed', array( 'date_modified' => time() - 10 * DAY_IN_SECONDS ) );
		$data = $this->report();
		$this->assertSame( array( $running, $overdue ), array_column( $data['items'], 'id' ) );
		$this->assertSame( array( 'running', 'overdue' ), array_column( $data['items'], 'kind' ) );
		$this->assertSame( 'running', \Hizzle\Noptin\Tasks\Main::get( $running )->get_status() );
		$this->assertSame( 'pending', \Hizzle\Noptin\Tasks\Main::get( $overdue )->get_status() );
	}

	/** Reuse the scheduler's configurable running timeout, including its disable switch. */
	public function test_running_timeout_filter() {
		$this->task( 'running' );
		$long = static function () { return HOUR_IN_SECONDS; };
		add_filter( 'noptin_tasks_failure_period', $long );
		$this->assertSame( array(), $this->report()['items'] );
		remove_filter( 'noptin_tasks_failure_period', $long );
		$disabled = static function () { return -1; };
		add_filter( 'noptin_tasks_failure_period', $disabled );
		$this->assertSame( array(), $this->report()['items'] );
		remove_filter( 'noptin_tasks_failure_period', $disabled );
		$this->assertCount( 1, $this->report()['items'] );
	}

	/** Failures use a rolling seven-day window, not chart dates or future modification times. */
	public function test_recent_failures_use_last_seven_days() {
		$recent = $this->task( 'failed', array( 'date_modified' => time() - 6 * DAY_IN_SECONDS ) );
		$this->task( 'failed', array( 'date_modified' => time() - 8 * DAY_IN_SECONDS ) );
		$this->task( 'failed', array( 'date_modified' => time() + DAY_IN_SECONDS ) );
		$this->assertSame( array( $recent ), array_column( $this->report()['items'], 'id' ) );
	}

	/** Every PHP consumer is permission checked, and the former endpoint is absent. */
	public function test_permissions_and_removed_route() {
		$this->task( 'failed' );
		$this->assertCount( 1, $this->report()['items'] );
		$request = new WP_REST_Request( 'GET', '/noptin/v1/dashboard/automation-attention' );
		$this->assertSame( 404, rest_get_server()->dispatch( $request )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array(), $this->report()['items'] );
		wp_set_current_user( 0 );
		$this->assertSame( array(), $this->report()['items'] );
	}
}
