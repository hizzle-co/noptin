<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Dashboard boot data must retain activity scope with or without a campaign selection. */
class Test_Dashboard_Report_Context extends Noptin_Regression_Test_Case {
	/** Boot data is available only to dashboard managers. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_actions( 'noptin_tasks_ensure_cron_scheduled' );
	}

	/** Operational warnings are embedded only on the main dashboard and retain direct run links. */
	public function test_automation_attention_is_embedded_only_on_main_dashboard() {
		$task = \Hizzle\Noptin\Tasks\Main::get( 0 );
		$task->set_props( array(
			'hook' => \Hizzle\Noptin\Tasks\Run_History::HOOK,
			'primary_id' => 123, 'status' => 'failed',
			'date_created' => time() - 2000, 'date_modified' => time() - 1000,
		) );
		$id = $task->save();
		$this->assertFalse( is_wp_error( $id ) );
		$data = $this->boot_data( array() );
		$this->assertSame( array( (int) $id ), array_column( $data['automation_attention']['items'], 'id' ) );
		$this->assertArrayNotHasKey( 'can_view_automation_attention', $data );
		$this->assertArrayNotHasKey( 'automation_attention_error', $data );
		$campaign_id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		foreach ( array( array( 'noptin_activity' => 'open' ), array( 'noptin_campaign' => $campaign_id ), array( 'noptin_email' => 'boot-scope@example.test' ) ) as $query ) {
			$this->assertArrayNotHasKey( 'automation_attention', $this->boot_data( $query ) );
		}
	}


	/**
	 * Capture the actual enqueued boot data without rendering a page or running browser scripts.
	 *
	 * @param array $query Dashboard query parameters.
	 * @return array Localized dashboard configuration.
	 */
	private function boot_data( $query ) {
		$scripts = $GLOBALS['wp_scripts'] ?? null;
		$styles  = $GLOBALS['wp_styles'] ?? null;
		$hook    = \Hizzle\Noptin\Dashboard\Main::$hook_suffix;
		try {
			$_GET = $query;
			$GLOBALS['wp_scripts'] = new WP_Scripts();
			$GLOBALS['wp_styles']  = new WP_Styles();
			\Hizzle\Noptin\Dashboard\Main::$hook_suffix = 'dashboard-context-fixture';
			\Hizzle\Noptin\Dashboard\Main::enqueue_scripts( 'dashboard-context-fixture' );
			foreach ( wp_scripts()->registered['noptin-dashboard']->extra['before'] as $inline ) {
				$prefix = 'window.noptinDashboard = ';
				if ( 0 === strpos( $inline, $prefix ) ) {
					return json_decode( substr( $inline, strlen( $prefix ), -1 ), true );
				}
			}
			$this->fail( 'Dashboard did not provide boot data.' );
		} finally {
			$GLOBALS['wp_scripts'] = $scripts;
			$GLOBALS['wp_styles'] = $styles;
			\Hizzle\Noptin\Dashboard\Main::$hook_suffix = $hook;
		}
	}

	/** Global activity views must not require inventing or selecting a campaign ID. */
	public function test_global_activity_scope_is_localized() {
		$data = $this->boot_data( array( 'noptin_activity' => 'CLICK' ) );
		$this->assertSame( 'click', $data['campaign']['activity'] );
		$this->assertArrayNotHasKey( 'id', $data['campaign'] );
		$this->assertArrayHasKey( 'subscriber_statuses', $data );
	}

	/** Unfiltered and malformed requests remain ordinary dashboard views. */
	public function test_unfiltered_and_non_scalar_activity_requests() {
		foreach ( array( array(), array( 'noptin_activity' => array( 'click' ) ) ) as $query ) {
			$data = $this->boot_data( $query );
			$this->assertArrayNotHasKey( 'campaign', $data );
		}
	}

	/** Selected campaigns preserve their identity and activity-specific date-range boot data. */
	public function test_campaign_identity_and_activity_are_preserved() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		\Hizzle\Noptin\Emails\Logs\Main::create( 'open', $id, 'dashboard-context@example.test' );
		$data = $this->boot_data( array( 'noptin_campaign' => $id, 'noptin_activity' => 'open' ) );
		$this->assertSame( $id, $data['campaign']['id'] );
		$this->assertSame( 'open', $data['campaign']['activity'] );
		$this->assertArrayHasKey( 'date_range', $data['campaign'] );
	}
}
