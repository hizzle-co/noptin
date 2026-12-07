<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Campaign queries must ignore content-plugin interference in every context. */
class Test_Campaign_Query_Isolation extends Noptin_Regression_Test_Case {

	/** Prepares an authorized caller without scheduling fixture newsletters. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_actions( 'noptin_newsletter_campaign_published' );
		remove_all_actions( 'noptin_send_newsletter' );
	}

	/**
	 * Creates a campaign without running publication or delivery hooks.
	 *
	 * @param string $status Campaign status.
	 * @param string $type Campaign type.
	 * @return int
	 */
	private function campaign( $status = 'draft', $type = 'newsletter' ) {
		$id = self::factory()->post->create(
			array(
				'post_type' => 'noptin-campaign',
				'post_status' => 'draft',
				'post_title' => 'Protected newsletter ' . wp_generate_uuid4(),
				'post_author' => get_current_user_id(),
				'meta_input' => array(
					'campaign_type' => $type,
					'campaign_data' => (object) array(
						'subject' => 'Protected subject',
						'email_type' => 'normal',
						'email_sender' => 'noptin',
						'content_normal' => '<p>Protected content.</p>',
					'custom_css' => '',
					),
				),
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		return $id;
	}

	/** Simulates product, language, and access constraints injected by content plugins. */
	private function interfere() {
		add_action( 'pre_get_posts', static function ( $query ) {
			$query->set( 'post_type', 'post' );
			$query->set( 'suppress_filters', false );
			$query->set( 'author', -12345 );
			$query->set( 'meta_query', array( array( 'key' => 'unrelated-language', 'value' => 'xx' ) ) );
			$query->set( 'tax_query', array( array( 'taxonomy' => 'category', 'terms' => array( -1 ) ) ) );
		}, PHP_INT_MAX - 1 );
		add_filter( 'posts_where', static function ( $where ) { return $where . ' AND 1=0'; }, PHP_INT_MAX );
	}

	/** Real REST pagination must count only campaigns with Noptin's original type restrictions. */
	public function test_rest_rows_and_totals_ignore_content_filters() {
		$ids = array( $this->campaign(), $this->campaign(), $this->campaign() );
		$other = $this->campaign( 'draft', 'email_template' );
		$post = self::factory()->post->create();
		$this->interfere();
		foreach ( array( 1, 2 ) as $page ) {
			$request = new WP_REST_Request( 'GET', '/wp/v2/noptin-campaign' );
			$request->set_query_params( array(
				'context' => 'edit', 'status' => 'draft', 'campaign_type' => 'newsletter',
				'include' => array_merge( $ids, array( $other, $post ) ),
				'per_page' => 2, 'page' => $page, 'orderby' => 'id', 'order' => 'asc',
			) );
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 3, (int) $response->get_headers()['X-WP-Total'] );
			$this->assertSame( 2, (int) $response->get_headers()['X-WP-TotalPages'] );
			$this->assertSame( array_slice( $ids, ( $page - 1 ) * 2, 2 ), array_column( $response->get_data(), 'id' ) );
		}
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'GET', '/wp/v2/noptin-campaign' );
		$request->set_param( 'context', 'edit' );
		$this->assertContains( rest_do_request( $request )->get_status(), array( 401, 403 ) );
	}

	/** Background selection and public archives use the same protection as REST. */
	public function test_queue_and_past_issues_ignore_content_filters() {
		$paused = $this->campaign( 'publish' );
		update_post_meta( $paused, 'paused', 1 );
		$completed = $this->campaign( 'publish' );
		update_post_meta( $completed, 'completed', 1 );
		$pending = $this->campaign( 'publish' );
		$this->campaign();
		$this->interfere();
		$selection = Hizzle\Noptin\Emails\Bulk\Main::get_pending_campaign_selection();
		$this->assertInstanceOf( Hizzle\Noptin\Emails\Email::class, $selection['campaign'] );
		$this->assertSame( $pending, $selection['campaign']->id );
		wp_set_current_user( 0 );
		$html = Hizzle\Noptin\Emails\Main::past_newsletters( array( 'show' => 'title' ) );
		$this->assertStringContainsString( get_the_title( $completed ), $html );
		$this->assertStringNotContainsString( get_the_title( $paused ), $html );
		$this->assertSame( 2, substr_count( $html, '<li ' ) );
	}

	/** Nested content queries keep their filters and cannot replace the campaign snapshot. */
	public function test_nested_queries_and_reused_query_objects() {
		$id = $this->campaign();
		$post = self::factory()->post->create();
		$nested = false;
		add_action( 'pre_get_posts', function ( $query ) use ( &$nested, $post ) {
			if ( 'noptin-campaign' !== ( $query->query['post_type'] ?? '' ) ) {
				return;
			}
			$nested = get_posts( array( 'post_type' => 'post', 'include' => array( $post ), 'suppress_filters' => false ) );
		}, 10 );
		$this->interfere();
		$query = new WP_Query( array( 'post_type' => array( 'noptin-campaign' ), 'post_status' => 'draft', 'fields' => 'ids', 'post__in' => array( $id ) ) );
		$this->assertSame( array( $id ), $query->posts );
		// The nested query used the scalar spelling; exercise it separately as well.
		$query->query( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft', 'fields' => 'ids', 'post__in' => array( $id ) ) );
		$this->assertSame( array(), $nested );
		$this->assertSame( array( $id ), $query->posts );
		$query->query( array( 'post_type' => 'post', 'fields' => 'ids', 'post__in' => array( $post ) ) );
		$this->assertSame( array(), $query->posts );
	}

	/** Ordinary post queries still return posts and retain third-party query and SQL filters. */
	public function test_post_queries_are_not_overridden() {
		$campaign = $this->campaign();
		$posts = self::factory()->post->create_many( 2 );
		$args = array( 'post_type' => 'post', 'fields' => 'ids', 'post__in' => $posts, 'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => false );
		$query = new WP_Query( $args );
		$this->assertSame( $posts, $query->posts );
		$sql_calls = 0;
		add_action( 'pre_get_posts', static function ( $query ) {
			if ( array( 'post' ) === (array) ( $query->query['post_type'] ?? array() ) ) {
				$query->set( 'posts_per_page', 1 );
			}
		}, 20 );
		add_filter( 'posts_where', static function ( $where, $query ) use ( &$sql_calls, $posts ) {
			if ( array( 'post' ) === (array) ( $query->query['post_type'] ?? array() ) ) {
				++$sql_calls;
				global $wpdb;
				$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID <> %d", $posts[0] );
			}
			return $where;
		}, 20, 2 );
		foreach ( array( 'post', array( 'post' ) ) as $post_type ) {
			// Running a campaign query first must not leave protection on subsequent posts.
			get_posts( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft', 'include' => array( $campaign ) ) );
			$args['post_type'] = $post_type;
			$query->query( $args );
			$this->assertSame( array( $posts[1] ), $query->posts );
			$this->assertSame( $post_type, $query->get( 'post_type' ) );
			$this->assertFalse( $query->get( 'suppress_filters' ) );
			$this->assertSame( 1, $query->get( 'posts_per_page' ) );
		}
		$this->assertSame( 2, $sql_calls );
	}
}
