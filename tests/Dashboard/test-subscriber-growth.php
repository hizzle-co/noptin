<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Lifecycle growth aggregates count transitions and keep period boundaries disjoint. */
class Test_Subscriber_Growth_Reports extends Noptin_Regression_Test_Case {
	/** Real REST aggregates count repeat activations and exclude campaign unsubscribes. */
	public function test_lifecycle_growth_preloads_use_total_events_and_exact_boundaries() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'timezone_string', 'UTC' );
		$email = wp_generate_uuid4() . '@example.test';
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
		$this->assertTrue( is_numeric( $id ) );
		noptin()->db()->delete_where( array( 'email' => $email ), 'email_logs' );
		foreach ( array(
			array( 'subscriber_activated', '2026-12-01 00:00:00' ),
			array( 'subscriber_deactivated', '2026-12-02 12:00:00' ),
			array( 'subscriber_activated', '2026-12-03 23:59:59' ),
			array( 'subscriber_deactivated', '2026-12-04 00:00:00' ),
			array( 'subscriber_activated', '2026-12-05 15:00:00' ),
			array( 'unsubscribe', '2026-12-01 12:00:00' ),
		) as list( $activity, $date ) ) {
			$log = \Hizzle\Noptin\Emails\Logs\Main::get( 0 );
			$log->set_props( array( 'email' => $email, 'activity' => $activity, 'date_created' => strtotime( $date . ' UTC' ) ) );
			$this->assertFalse( is_wp_error( $log->save() ) );
		}
		$paths = \Hizzle\Noptin\Dashboard\Preload::get_paths( array(
			'campaign' => array( 'date_range' => array( 'start' => '2026-12-01', 'end' => '2026-12-03', 'groupBy' => 'day' ) ),
		) );
		$found = array();
		foreach ( $paths as $path ) {
			parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $query );
			if ( ( $query['activity'] ?? null ) !== array( 'subscriber_activated', 'subscriber_deactivated' ) ) {
				continue;
			}
			$this->assertSame( array( 'id' => 'COUNT' ), $query['aggregate'] );
			$this->assertArrayNotHasKey( 'campaign_id', $query );
			$request = new WP_REST_Request( 'GET', wp_parse_url( $path, PHP_URL_PATH ) );
			// Isolate this fixture while retaining the production aggregate and time predicates.
			$request->set_query_params( $query + array( 'email' => $email ) );
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status() );
			$counts = array();
			foreach ( $response->get_data() as $row ) {
				$row = (array) $row;
				$counts[ $row['activity'] ] = ( $counts[ $row['activity'] ] ?? 0 ) + (int) $row['count_id'];
			}
			if ( isset( $query['groupby']['date_created'] ) ) {
				$this->assertSame( 2, $counts['subscriber_activated'] );
				$this->assertSame( 1, $counts['subscriber_deactivated'] );
				$this->assertSame( '2026-12-04T00:00:00.000Z', $query['date_created_before'] );
				$found[] = 'period';
			} else {
				$this->assertSame( 1, $counts['subscriber_activated'] );
				$this->assertSame( 1, $counts['subscriber_deactivated'] );
				$this->assertSame( '2026-12-03T23:59:59.000Z', $query['date_created_after'] );
				$this->assertArrayNotHasKey( 'date_created_before', $query );
				$found[] = 'after';
			}
		}
		$this->assertSame( array( 'period', 'after' ), $found );
	}
}