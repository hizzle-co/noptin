<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Subscriber record actions link to the current email's activity dashboard. */
class Test_Subscriber_Dashboard_Action extends Noptin_Regression_Test_Case {
	/** Run as a dashboard manager without sending fixture emails or executing tasks. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_actions( 'noptin_tasks_ensure_cron_scheduled' );
	}

	/** REST record actions retain exact email encoding for active and unsubscribed records. */
	public function test_dashboard_action_uses_current_email_in_rest_records() {
		foreach ( array( 'subscribed', 'unsubscribed' ) as $status ) {
			$email = 'dashboard+' . wp_generate_uuid4() . '@example.test';
			$id = add_noptin_subscriber( array( 'email' => $email, 'status' => $status ) );
			$this->assertFalse( is_wp_error( $id ) );
			$request = new WP_REST_Request( 'GET', '/noptin/v1/subscribers/' . $id );
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status() );
			$actions = array_column( $response->get_data()['hizzlewp_actions'], null, 'id' );
			$this->assertArrayHasKey( 'manage_preferences_url', $actions );
			$this->assertArrayHasKey( 'view_activity_dashboard', $actions );
			$action = $actions['view_activity_dashboard'];
			$this->assertSame( 'View activity dashboard', $action['text'] );
			// A missing optional flag keeps this link in the actions menu.
			$this->assertFalse( $action['isPrimary'] ?? false );
			$this->assertSame( 'chart-area', $action['icon'] );
			$this->assertStringContainsString( '%2B', $action['href'] );
			parse_str( wp_parse_url( $action['href'], PHP_URL_QUERY ), $query );
			$this->assertSame( array( 'page' => 'noptin', 'noptin_email' => $email ), $query );
		}
	}

	/** Subscriber-only operators do not see a link to a dashboard they cannot access. */
	public function test_dashboard_action_requires_dashboard_access() {
		$id = add_noptin_subscriber( array( 'email' => wp_generate_uuid4() . '@example.test', 'status' => 'unsubscribed' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $user_id )->add_cap( get_noptin_collection_capability( 'subscribers' ) );
		wp_set_current_user( $user_id );
		$this->assertFalse( current_user_can_manage_noptin() );
		$actions = noptin_get_subscriber( $id )->get_hizzlewp_actions();
		$this->assertNotContains( 'view_activity_dashboard', array_column( $actions, 'id' ) );
	}
}