<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Lifecycle growth aggregates count transitions and keep period boundaries disjoint. */
class Test_Subscriber_Growth_Reports extends Noptin_Regression_Test_Case {
	/** A campaign opt-out by a non-subscriber records email activity without changing audience growth. */
	public function test_non_subscriber_campaign_unsubscribe_does_not_change_audience_growth() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		update_option( 'timezone_string', 'UTC' );
		$this->assertTrue( is_numeric( add_noptin_subscriber( array(
			'email' => wp_generate_uuid4() . '@example.test', 'status' => 'subscribed',
		) ) ) );
		$email = wp_generate_uuid4() . '@example.test';
		$this->assertFalse( noptin_get_subscriber( $email )->exists() );
		$campaign = self::factory()->post->create( array(
			'post_type' => 'noptin-campaign', 'post_status' => 'draft',
			'post_title' => 'Non-subscriber unsubscribe fixture',
			'meta_input' => array( 'campaign_type' => 'newsletter' ),
		) );
		$totals = new WP_REST_Request( 'GET', '/noptin/v1/subscribers/aggregate' );
		$totals->set_query_params( array(
			'aggregate' => array( 'id' => 'COUNT' ),
			'groupby' => array( 'status' => 'status' ), 'status' => 'subscribed',
		) );
		$before = rest_do_request( $totals );
		$this->assertSame( 200, $before->get_status() );
		$this->assertGreaterThan( 0, array_sum( array_column( $before->get_data(), 'count_id' ) ) );

		// Exercise the confirmed unsubscribe-link handler as an anonymous email recipient.
		\Hizzle\Noptin\Emails\Main::$current_email = new \Hizzle\Noptin\Emails\Email( $campaign );
		\Hizzle\Noptin\Emails\Main::$current_email_recipient = array( 'email' => $email );
		wp_set_current_user( 0 );
		\Hizzle\Noptin\Subscribers\Actions::unsubscribe_user();
		wp_set_current_user( $admin );

		$subscriber = noptin_get_subscriber( $email );
		$this->assertTrue( $subscriber->exists() );
		$this->assertSame( 'unsubscribed', $subscriber->get_status() );
		$after = rest_do_request( $totals );
		$this->assertSame( 200, $after->get_status() );
		$this->assertEquals( $before->get_data(), $after->get_data() );
		$logs = \Hizzle\Noptin\Emails\Logs\Main::query( array( 'email' => $email ) );
		$this->assertCount( 1, $logs );
		$log = reset( $logs );
		$this->assertSame( 'unsubscribe', $log->get( 'activity' ) );
		$this->assertSame( $campaign, (int) $log->get( 'campaign_id' ) );

		// Both production chart queries must return no activation/deactivation for this recipient.
		$today = gmdate( 'Y-m-d' );
		$paths = \Hizzle\Noptin\Dashboard\Preload::get_paths( array(
			'campaign' => array( 'date_range' => array( 'start' => $today, 'end' => $today, 'groupBy' => 'day' ) ),
		) );
		$checked = 0;
		foreach ( $paths as $path ) {
			parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $query );
			if ( ( $query['activity'] ?? null ) !== array( 'subscriber_activated', 'subscriber_deactivated' ) ) {
				continue;
			}
			$request = new WP_REST_Request( 'GET', wp_parse_url( $path, PHP_URL_PATH ) );
			$request->set_query_params( $query + array( 'email' => $email ) );
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( array(), $response->get_data() );
			++$checked;
		}
		$this->assertSame( 2, $checked );
	}

	/** Repeated campaign unsubscribe clicks remove an active subscriber from the audience exactly once. */
	public function test_active_subscriber_repeated_campaign_unsubscribe_counts_one_deactivation() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		update_option( 'timezone_string', 'UTC' );
		$email = wp_generate_uuid4() . '@example.test';
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
		$this->assertTrue( is_numeric( $id ) );
		$this->assertSame( 'subscribed', noptin_get_subscriber( $email )->get_status() );
		$campaign = self::factory()->post->create( array(
			'post_type' => 'noptin-campaign', 'post_status' => 'draft',
			'post_title' => 'Repeated campaign unsubscribe fixture',
			'meta_input' => array( 'campaign_type' => 'newsletter' ),
		) );
		$totals = new WP_REST_Request( 'GET', '/noptin/v1/subscribers/aggregate' );
		$totals->set_query_params( array(
			'aggregate' => array( 'id' => 'COUNT' ),
			'groupby' => array( 'status' => 'status' ), 'status' => 'subscribed',
		) );
		$before = rest_do_request( $totals );
		$this->assertSame( 200, $before->get_status() );
		$active_before = (int) array_sum( array_column( $before->get_data(), 'count_id' ) );
		$this->assertGreaterThan( 0, $active_before );

		$today = gmdate( 'Y-m-d' );
		$paths = \Hizzle\Noptin\Dashboard\Preload::get_paths( array(
			'campaign' => array( 'date_range' => array( 'start' => $today, 'end' => $today, 'groupBy' => 'day' ) ),
		) );
		$growth = null;
		foreach ( $paths as $path ) {
			parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $query );
			if ( ( $query['activity'] ?? null ) === array( 'subscriber_activated', 'subscriber_deactivated' ) && isset( $query['groupby']['date_created'] ) ) {
				$growth = new WP_REST_Request( 'GET', wp_parse_url( $path, PHP_URL_PATH ) );
				$growth->set_query_params( $query + array( 'email' => $email ) );
				break;
			}
		}
		$this->assertInstanceOf( WP_REST_Request::class, $growth );

		foreach ( array( 1, 2, 3 ) as $click ) {
			// Each confirmed click uses the same campaign link as an anonymous recipient.
			\Hizzle\Noptin\Emails\Main::$current_email = new \Hizzle\Noptin\Emails\Email( $campaign );
			\Hizzle\Noptin\Emails\Main::$current_email_recipient = array( 'email' => $email );
			wp_set_current_user( 0 );
			\Hizzle\Noptin\Subscribers\Actions::unsubscribe_user();
			wp_set_current_user( $admin );
			$this->assertSame( 'unsubscribed', noptin_get_subscriber( $email )->get_status(), 'Click ' . $click );

			$response = rest_do_request( $growth );
			$this->assertSame( 200, $response->get_status() );
			$counts = array();
			foreach ( $response->get_data() as $row ) {
				$row = (array) $row;
				$counts[ $row['activity'] ] = ( $counts[ $row['activity'] ] ?? 0 ) + (int) $row['count_id'];
			}
			// Retain the original signup activation; unsubscribe clicks must never add another.
			$this->assertSame( 1, $counts['subscriber_activated'] ?? 0, 'Click ' . $click );
			$this->assertSame( 1, $counts['subscriber_deactivated'] ?? 0, 'Click ' . $click );
			$after = rest_do_request( $totals );
			$this->assertSame( 200, $after->get_status() );
			$this->assertSame( $active_before - 1, (int) array_sum( array_column( $after->get_data(), 'count_id' ) ), 'Click ' . $click );
			$this->assertSame( 1, (int) \Hizzle\Noptin\Emails\Logs\Main::query( array(
				'email' => $email, 'campaign_id' => $campaign, 'activity' => 'unsubscribe',
			), 'count' ), 'Click ' . $click );
			$this->assertSame( 1, (int) get_post_meta( $campaign, '_noptin_unsubscribed', true ), 'Click ' . $click );
		}
	}
	/** Real REST aggregates count repeat activations and exclude campaign unsubscribes. */
	public function test_lifecycle_growth_preloads_use_total_events_and_exact_boundaries() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'timezone_string', 'UTC' );
		$email = wp_generate_uuid4() . '@example.test';
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
		$this->assertTrue( is_numeric( $id ) );
		global $wpdb;
		// Datastore cleanup can TRUNCATE an empty log table and commit the test subscriber.
		$wpdb->delete( $wpdb->prefix . 'noptin_email_logs', array( 'email' => $email ) );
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