<?php

namespace Hizzle\Noptin\Tests\Automation_Rules;

require_once __DIR__ . '/includes/class-actions-test-case.php';

/**
 * Tests for the loop automation action.
 */
class Test_Loop_Action extends Actions_Test_Case {

	/** Verify loaded records, ID resolution, and empty IDs in a global post context. */
	public function test_collection_iteration_labels_resolve_ids_and_accept_loaded_records() {
		$action = new \Hizzle\Noptin\Automation_Rules\Actions\Loop();
		$label = new \ReflectionMethod( $action, 'collection_iteration_label' );
		$label->setAccessible( true );

		$posts = \Hizzle\Noptin\Objects\Store::get( 'post' );
		$id = self::factory()->post->create( array( 'post_title' => 'Iteration title', 'post_status' => 'publish' ) );
		$this->assertContains( $id, $posts->get_all( array() ) );
		$this->assertSame( 'Iteration title', $label->invoke( $action, $id, $posts ) );
		$this->assertSame( 'Iteration title', $label->invoke( $action, $posts->get( $id ), $posts ) );
		wp_update_post( array( 'ID' => $id, 'post_title' => '' ) );
		$this->assertSame( 'ID #' . $id, $label->invoke( $action, $id, $posts ) );
		$had_post = array_key_exists( 'post', $GLOBALS );
		$previous_post = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = get_post( $id );
		try {
			foreach ( array( 0, '0', '', null, false ) as $empty_id ) {
				$this->assertSame( '', $label->invoke( $action, $empty_id, $posts ), 'Empty IDs must not resolve the global post.' );
			}
		} finally {
			if ( $had_post ) {
				$GLOBALS['post'] = $previous_post;
			} else {
				unset( $GLOBALS['post'] );
			}
		}

		$users = new \Hizzle\Noptin\Objects\Users( 'user', 'Users', 'User' );
		$user_id = self::factory()->user->create( array( 'user_email' => 'loop-label@example.test', 'display_name' => 'Loop person' ) );
		$this->assertSame( 'loop-label@example.test', $label->invoke( $action, $user_id, $users ) );
		$person = $users->get( $user_id );
		$this->assertSame( 'loop-label@example.test', $label->invoke( $action, $person, $users ) );
		$person->external->user_email = '';
		$users->title_field = 'display_name';
		$this->assertSame( 'Loop person', $label->invoke( $action, $person, $users ) );
	}

	/** Collection values survive nested task serialization and resolve anew for each iteration. */
	public function test_nested_collection_children_resolve_current_items_and_filters() {
		$actions = \Hizzle\Noptin\Automation_Rules\Actions\Main::$actions;
		\Hizzle\Noptin\Automation_Rules\Actions\Main::add( new Test_Loop_Settings_Action() );
		Test_Loop_Settings_Action::$values = array();
		$titles = array( 'First [[loop_literal]]', 'Second &#091;literal&#093;' );
		$ids = array();
		foreach ( $titles as $title ) {
			$ids[] = self::factory()->post->create( array( 'post_title' => $title, 'post_status' => 'publish' ) );
		}
		// The collection supplies WordPress-rendered titles, whose entity spelling can change.
		$titles = array_map( 'get_the_title', $ids );
		try {
			$outer = $this->create_rule( 'loop', array( 'loop_over' => 'post', 'max_iterations' => 2, 'post' => array( 'post__in' => $ids, 'orderby' => 'ID', 'order' => 'ASC' ) ) );
			$outer_prefix = $outer->get_meta( 'uuid' ) ?: $outer->get_id();
			$inner = $this->create_rule( 'loop', array( 'loop_over' => 'post', 'max_iterations' => 1, 'post' => array( 'post__in' => array( '[[' . $outer_prefix . '.post.id]]' ) ) ), $outer->get_id() );
			$inner_prefix = $inner->get_meta( 'uuid' ) ?: $inner->get_id();
			$settings = array(
				'outer' => '[[' . $outer_prefix . '.post.title]]',
				'inner' => '[[' . $inner_prefix . '.post.title]]',
				'index' => '[[' . $outer_prefix . '.index]]',
			);
			$body = $this->create_rule( 'loop_settings_fixture', $settings, $inner->get_id() );
			$descendant = $this->create_rule( 'loop_settings_fixture', $settings, $body->get_id() );
			$this->run_rule( $outer );
			$this->drain_pending_automation_tasks();
			$this->assertCount( 4, Test_Loop_Settings_Action::$values );
			foreach ( array( $body->get_id(), $descendant->get_id() ) as $rule_id ) {
				$runs = array_values( array_filter( Test_Loop_Settings_Action::$values, static function ( $run ) use ( $rule_id ) { return $run['rule_id'] === $rule_id; } ) );
				$this->assertCount( 2, $runs );
				$this->assertEqualsCanonicalizing( $titles, array_column( $runs, 'outer' ) );
				foreach ( $runs as $run ) {
					$this->assertSame( $run['outer'], $run['inner'], 'Inner filters must select the current outer collection item.' );
					$this->assertSame( (string) array_search( $run['outer'], $titles, true ), $run['index'] );
				}
			}
			$this->assertSame( $settings, array_intersect_key( $body->get_action_settings( 'edit' ), $settings ) );
		} finally {
			\Hizzle\Noptin\Automation_Rules\Actions\Main::$actions = $actions;
			Test_Loop_Settings_Action::$values = array();
		}
	}

	/** Batched people loops use serializable IDs and the editor prefix, not the collection alias. */
	public function test_people_collection_tags_reach_nested_children() {
		$actions = \Hizzle\Noptin\Automation_Rules\Actions\Main::$actions;
		\Hizzle\Noptin\Automation_Rules\Actions\Main::add( new Test_Loop_Settings_Action() );
		Test_Loop_Settings_Action::$values = array();
		$original = \Hizzle\Noptin\Objects\Store::get( 'user' );
		$users = clone $original;
		$users->can_list = true;
		$users->email_sender_options = 'wp_users_options';
		$users->smart_tags_prefix = 'person_alias';
		\Hizzle\Noptin\Objects\Store::add( $users );
		$emails = array( 'loop-person-one@example.test', 'loop-person-two@example.test' );
		$ids = array();
		foreach ( $emails as $email ) { $ids[] = self::factory()->user->create( array( 'user_email' => $email ) ); }
		$recipients = static function ( $batch, $campaign, $options, $size, $offset ) use ( $ids ) { return 0 === $offset ? $ids : array(); };
		add_filter( 'noptin_user_newsletter_recipients', $recipients, 100, 5 );
		add_filter( 'noptin_email_editor_objects', array( $users, 'register_object' ), 100 );
		try {
			$outer = $this->create_rule( 'loop', array( 'loop_over' => 'user', 'max_iterations' => 2 ) );
			$prefix = $outer->get_meta( 'uuid' ) ?: $outer->get_id();
			$inner = $this->create_rule( 'loop', array( 'loop_over' => 'numbers', 'number_start' => 1, 'number_end' => 1 ), $outer->get_id() );
			$body = $this->create_rule( 'loop_settings_fixture', array( 'outer' => '[[' . $prefix . '.user.email]]' ), $inner->get_id() );
			$this->run_rule( $outer );
			$this->drain_pending_automation_tasks();
			$this->assertCount( 2, Test_Loop_Settings_Action::$values );
			$this->assertEqualsCanonicalizing( $emails, array_column( Test_Loop_Settings_Action::$values, 'outer' ) );
		} finally {
			remove_filter( 'noptin_user_newsletter_recipients', $recipients, 100 );
			remove_filter( 'noptin_email_editor_objects', array( $users, 'register_object' ), 100 );
			\Hizzle\Noptin\Objects\Store::add( $original );
			\Hizzle\Noptin\Automation_Rules\Actions\Main::$actions = $actions;
			Test_Loop_Settings_Action::$values = array();
		}
	}

	public function test_loop_action_loops_over_number_range() {
		list( $loop ) = $this->create_loop_with_body(
			array(
				'loop_over'      => 'numbers',
				'number_start'   => 1,
				'number_end'     => 3,
				'number_step'    => 1,
				'max_iterations' => 0,
			)
		);

		$this->run_rule( $loop );
		$this->drain_pending_automation_tasks();

		$this->assertCount( 3, Test_Spy_Action::$runs );
		$this->assert_extra_arg_values( Test_Spy_Action::$runs[0], array( 1, 0 ) );
		$this->assert_extra_arg_values( Test_Spy_Action::$runs[1], array( 2, 1 ) );
		$this->assert_extra_arg_values( Test_Spy_Action::$runs[2], array( 3, 2 ) );
	}

	public function test_loop_action_respects_number_step_direction_and_max_iterations() {
		list( $loop ) = $this->create_loop_with_body(
			array(
				'loop_over'      => 'numbers',
				'number_start'   => 5,
				'number_end'     => 1,
				'number_step'    => 2,
				'max_iterations' => 2,
			)
		);

		$this->run_rule( $loop );
		$this->drain_pending_automation_tasks();

		$this->assertCount( 2, Test_Spy_Action::$runs );
		$this->assert_extra_arg_values( Test_Spy_Action::$runs[0], array( 5, 0 ) );
		$this->assert_extra_arg_values( Test_Spy_Action::$runs[1], array( 3, 1 ) );
	}

	public function test_loop_action_loops_over_subscribers_collection() {
		add_noptin_subscriber(
			array(
				'email' => 'loop-one@example.com',
				'name'  => 'Loop One',
			)
		);
		add_noptin_subscriber(
			array(
				'email' => 'loop-two@example.com',
				'name'  => 'Loop Two',
			)
		);

		list( $loop ) = $this->create_loop_with_body(
			array(
				'loop_over'      => 'subscribers',
				'max_iterations' => 2,
			)
		);

		$this->assertSame( 'subscribers', $loop->get_action_setting( 'loop_over' ) );

		$this->run_rule( $loop );
		$this->drain_pending_automation_tasks();

		$this->assertCount( 2, Test_Spy_Action::$runs );
		$this->assertArrayHasKey( 'provided_collections', Test_Spy_Action::$runs[0]['args'] );
		foreach ( Test_Spy_Action::$runs as $run ) {
			$provided = $run['args']['provided_collections'][0];
			$this->assertSame( 'subscribers', $provided['type'] );
			$this->assertIsNumeric( $provided['item'] );
			$this->assertStringEndsWith( '.subscribers', $provided['prefix'] );
		}
		$this->assert_extra_arg_values( Test_Spy_Action::$runs[0], array( 0 ) );
		$this->assert_extra_arg_values( Test_Spy_Action::$runs[1], array( 1 ) );
	}

	/**
	 * @dataProvider file_loop_provider
	 */
	public function test_loop_action_loops_over_files( $type, $file, $first_email, $first_name ) {
		if ( 'xml' === $type && ! class_exists( '\XMLReader' ) && ! function_exists( 'simplexml_load_string' ) ) {
			$this->markTestSkipped( 'XML loop tests require XMLReader or SimpleXML.' );
		}

		// The plugin checkout may be outside ABSPATH in the test environment.
		$fixture = trailingslashit( ABSPATH ) . 'noptin-loop-' . wp_generate_uuid4() . '.' . $type;

		try {
			$this->assertTrue( copy( $this->fixture_path( $file ), $fixture ) );

			list( $loop ) = $this->create_loop_with_body(
				array(
					'loop_over'      => $type,
					'file'           => $fixture,
					'max_iterations' => 2,
				)
			);

			$this->run_rule( $loop );
			$this->drain_pending_automation_tasks();

			$this->assertCount( 2, Test_Spy_Action::$runs );
			$this->assert_extra_arg_values( Test_Spy_Action::$runs[0], array( $first_email, $first_name, 0 ) );
			$this->assert_extra_arg_values( Test_Spy_Action::$runs[1], array( 1 ) );
		} finally {
			wp_delete_file( $fixture );
		}
	}

	public function file_loop_provider() {
		return array(
			'csv'  => array( 'csv', 'loop.csv', 'ada@example.com', 'Ada Lovelace' ),
			'json' => array( 'json', 'loop.json', 'grace@example.com', 'Grace Hopper' ),
			'xml'  => array( 'xml', 'loop.xml', 'marie@example.com', 'Marie Curie' ),
		);
	}

	public function test_loop_end_runs_once_after_loop_body() {
		list( $loop, $body ) = $this->create_loop_with_body(
			array(
				'loop_over'      => 'numbers',
				'number_start'   => 1,
				'number_end'     => 2,
				'number_step'    => 1,
				'max_iterations' => 0,
			),
			true
		);

		$this->run_rule( $loop );
		$this->drain_pending_automation_tasks();

		$run_ids = wp_list_pluck( Test_Spy_Action::$runs, 'rule_id' );

		$this->assertCount( 3, $run_ids );
		$this->assertSame( $body->get_id(), $run_ids[0] );
		$this->assertSame( $body->get_id(), $run_ids[1] );
		$this->assertNotSame( $body->get_id(), $run_ids[2] );
	}
}

/** Capture settings through the normal action wrapper without performing an external operation. */
class Test_Loop_Settings_Action extends Test_Spy_Action {
	public static $values = array();
	/** @inheritdoc */
	public function get_id() { return 'loop_settings_fixture'; }
	/** @inheritdoc */
	public function get_settings() { return array( 'outer' => array(), 'inner' => array(), 'index' => array() ); }
	/** @inheritdoc */
	public function run( $subject, $rule, $args ) {
		self::$values[] = array( 'rule_id' => $rule->get_id() ) + $rule->get_action_settings();
		return true;
	}
}
