<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Corrupted campaign lists reject foreign posts and preserve their actual query diagnostics. */
class Test_Campaign_Query_Diagnostics extends Noptin_Regression_Test_Case {

	/** Prepares an authorized caller and an empty Noptin debug log. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( 'noptin_logged_messages' );
	}

	/** Removes diagnostic messages from the disposable test database. */
	public function tear_down() {
		delete_option( 'noptin_logged_messages' );
		parent::tear_down();
	}

	/** Creates a draft fixture of the requested type. @param string $type Post type. @return int */
	private function record( $type ) {
		return self::factory()->post->create( array(
			'post_type' => $type, 'post_status' => 'draft', 'post_author' => get_current_user_id(),
			'post_title' => 'Diagnostic fixture',
			'meta_input' => 'noptin-campaign' === $type ? array( 'campaign_type' => 'newsletter' ) : array(),
		) );
	}

	/** Requests actual REST list rows. @param array $ids Included IDs. @return WP_REST_Response */
	private function listing( $ids ) {
		$request = new WP_REST_Request( 'GET', '/wp/v2/noptin-campaign' );
		$request->set_query_params( array(
			'context' => 'edit', 'status' => 'draft', 'campaign_type' => 'newsletter',
			'include' => $ids, '_fields' => 'id,type,noptin_list',
		) );
		return rest_do_request( $request );
	}

	/** A callback running after query restoration must not expose ordinary posts. */
	public function test_late_post_type_override_is_rejected_and_logs_its_sql() {
		$campaign = $this->record( 'noptin-campaign' );
		$post = $this->record( 'post' );
		add_action( 'pre_get_posts', static function ( $query ) {
			if ( $query->get( 'noptin_campaign_list_query' ) ) {
				$query->set( 'post_type', 'post' );
			}
		}, PHP_INT_MAX );
		$response = $this->listing( array( $campaign, $post ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
		// Preserve SQL-derived totals rather than inventing replacement pagination counts.
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
		$log = implode( "\n", array_column( get_logged_noptin_messages(), 'msg' ) );
		$this->assertStringContainsString( 'rejected invalid campaign list records', $log );
		$this->assertStringContainsString( '[id] => ' . $post, $log );
		$this->assertStringContainsString( '[post_type] => post', $log );
		$this->assertStringContainsString( '[requested_post_type] => noptin-campaign', $log );
		$this->assertStringContainsString( '[final_post_type] => post', $log );
		$this->assertStringContainsString( "post_type = 'post'", $log );
		$this->assertStringContainsString( '[caller] => ', $log );
		$this->assertSame( 1, substr_count( $log, 'rejected invalid campaign list records' ) );
	}

	/** Short-circuit filters can supply mixed records even though SQL targets campaigns. */
	public function test_short_circuited_results_keep_only_valid_campaigns() {
		$campaign = $this->record( 'noptin-campaign' );
		$post = $this->record( 'post' );
		add_filter( 'posts_pre_query', static function ( $posts, $query ) use ( $campaign, $post ) {
			if ( $query->get( 'noptin_campaign_list_query' ) ) {
				return array( get_post( $campaign ), get_post( $post ) );
			}
			return $posts;
		}, 10, 2 );
		$response = $this->listing( array( $campaign, $post ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $campaign ), array_column( $response->get_data(), 'id' ) );
		$log = implode( "\n", array_column( get_logged_noptin_messages(), 'msg' ) );
		$this->assertStringContainsString( '[post_type] => post', $log );
		$this->assertStringContainsString( "post_type = 'noptin-campaign'", $log );
	}

	/** Zero IDs injected by a results filter cannot substitute the current global post. */
	public function test_zero_ids_are_rejected_without_using_the_global_post() {
		$campaign = $this->record( 'noptin-campaign' );
		$missing = $this->record( 'noptin-campaign' );
		$stale = get_post( $missing );
		wp_delete_post( $missing, true );
		$zero = clone $stale;
		$zero->ID = 0;
		add_filter( 'posts_pre_query', static function ( $posts, $query ) use ( $campaign, $stale, $zero ) {
			return $query->get( 'noptin_campaign_list_query' ) ? array( get_post( $campaign ), $zero ) : $posts;
		}, 10, 2 );
		$response = $this->listing( array( $campaign ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $campaign ), array_column( $response->get_data(), 'id' ) );
		$log = implode( "\n", array_column( get_logged_noptin_messages(), 'msg' ) );

		$this->assertStringContainsString( '[id] => 0', $log );
	}
	/** Healthy lists and unrelated content queries must not generate corruption reports. */
	public function test_healthy_and_unrelated_queries_stay_quiet() {
		$campaign = $this->record( 'noptin-campaign' );
		$before = count( $GLOBALS['wp_filter']['pre_get_posts']->callbacks[PHP_INT_MIN] );
		$response = $this->listing( array( $campaign ) );
		$this->assertSame( array( $campaign ), array_column( $response->get_data(), 'id' ) );
		$this->assertSame( $before, count( $GLOBALS['wp_filter']['pre_get_posts']->callbacks[PHP_INT_MIN] ) );
		$post = $this->record( 'post' );
		$this->assertCount( 1, get_posts( array( 'post_type' => 'post', 'post_status' => 'draft', 'include' => array( $post ) ) ) );
		$this->assertSame( '', implode( "\n", array_column( get_logged_noptin_messages(), 'msg' ) ) );
	}
}