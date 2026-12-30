<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Dashboard chart preloads must preserve REST permissions, scopes, and counts. */
class Test_Dashboard_Preload extends Noptin_Regression_Test_Case {
	/** Preloaded charts retain scoped counts while tables are left to asynchronous REST calls. */
	public function test_email_preloads_preserve_scope_without_tables() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		$email = 'preload+' . wp_generate_password( 12, false ) . '@example.test';
		$logs = '\Hizzle\Noptin\Emails\Logs\Main';
		$logs::create( 'send', $id, $email, 1 );
		$logs::create( 'send', $id, $email, 0 );
		$logs::create( 'send', $id, 'other@example.test', 1 );
		$logs::create( 'click', $id, $email, 'https://example.test/first' );
		$logs::create( 'click', $id, $email, 'https://example.test/second' );
		$data = array( 'email' => array( 'address' => $email ) );
		$scripts = $GLOBALS['wp_scripts'];
		// The browser poll runs pending jobs and can TRUNCATE the task table,
		// committing these fixtures. Keep the chart REST requests real.
		$skip_poll = static function ( $result, $server, $request ) {
			return '/wp/v2/noptin-campaign/browser' === $request->get_route() ? new WP_REST_Response( array() ) : $result;
		};
		add_filter( 'rest_pre_dispatch', $skip_poll, 10, 3 );
		try {
			$GLOBALS['wp_scripts'] = new WP_Scripts();
			wp_register_script( 'wp-api-fetch', false );
			\Hizzle\Noptin\Dashboard\Preload::load( $data );
			$inline = wp_scripts()->get_data( 'wp-api-fetch', 'after' );
			$prefix = 'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( ';
			$preloads = array_values( array_filter( $inline, static function ( $script ) use ( $prefix ) { return is_string( $script ) && 0 === strpos( $script, $prefix ); } ) );
			$this->assertCount( 1, $preloads );
			$cache = json_decode( substr( $preloads[0], strlen( $prefix ), -5 ), true );
			$this->assertIsArray( $cache );
			$found_clicks = false;
			$found_sends = false;
			foreach ( $cache as $path => $response ) {
				parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $query );
				if ( ( $query['email'] ?? '' ) !== $email ) continue;
				$this->assertArrayNotHasKey( 'per_page', $query );
				$this->assertNotSame( '/noptin/v1/email_logs', wp_parse_url( $path, PHP_URL_PATH ) );
				if ( 'send' === ( $query['activity_not'] ?? '' ) && count( $response['body'] ) ) {
					$found_clicks = true;
					$this->assertSame( 'click', $response['body'][0]['activity'] );
					$this->assertSame( 2, (int) $response['body'][0]['count_id'] );
					$this->assertSame( 1, (int) $response['body'][0]['count_unique'] );
				}
				if ( 'send' === ( $query['activity'] ?? '' ) && 'campaign_id' === ( $query['groupby']['campaign_id'] ?? '' ) && count( $response['body'] ) ) {
					$found_sends = true;
					$this->assertSame( '1', $query['activity_info'] );
					$this->assertSame( 1, (int) $response['body'][0]['count_id'], wp_json_encode( array( $query, $response['body'] ) ) );
				}
			}
			$this->assertTrue( $found_clicks, 'Click chart data must be preloaded.' );
			$this->assertTrue( $found_sends, 'Successful send results must be preloaded.' );
		} finally {
			remove_filter( 'rest_pre_dispatch', $skip_poll );
			$GLOBALS['wp_scripts'] = $scripts;
		}
	}

	/** Visitors without dashboard access must not trigger report preloads. */
	public function test_preloads_require_dashboard_permission() {
		wp_set_current_user( 0 );
		$scripts = $GLOBALS['wp_scripts'];
		try {
			$GLOBALS['wp_scripts'] = new WP_Scripts();
			wp_register_script( 'wp-api-fetch', false );
			$before = wp_scripts()->get_data( 'wp-api-fetch', 'after' );
			\Hizzle\Noptin\Dashboard\Preload::load( array() );
			$this->assertSame( $before, wp_scripts()->get_data( 'wp-api-fetch', 'after' ) );
		} finally {
			$GLOBALS['wp_scripts'] = $scripts;
		}
	}
}



