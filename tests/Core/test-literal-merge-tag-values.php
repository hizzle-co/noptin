<?php
/** Regression coverage for literal data in forms, automations, and email templates. */
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Core\Dynamic_Content_Tags;
use Hizzle\Noptin\Automation_Rules\Smart_Tags;
use Hizzle\Noptin\Emails\Generate\Generator;
use Hizzle\Noptin\Forms\Main as Forms;

/** Exercise production renderers and observe forbidden nested callback execution. */
class Test_Literal_Merge_Tag_Values extends Noptin_Regression_Test_Case {
	/** @var int Number of privileged tag callbacks executed. */
	private $executions;
	/** @var mixed Original trigger-specific email tags. */
	private $original_smart_tags;
	/** @var mixed Original form submission listener. */
	private $original_listener;

	/** Finalize a standalone test output explicitly, as an output consumer would.
	 * @param callable $callback Rendering operation.
	 * @return mixed Final literal output.
	 */
	private function finish( $callback ) { return Dynamic_Content_Tags::restore_literals( $callback() ); }

	/** Install a side-effecting tag without requiring a third-party store. */
	public function set_up() {
		parent::set_up();
		$this->executions = 0;
		$this->original_smart_tags = noptin()->emails->tags->smart_tags;
		$this->original_listener = Forms::$listener;
		noptin()->emails->tags->smart_tags = null;
		noptin()->emails->tags->add_tag( 'noptin_coupon_code', array( 'callback' => function () {
			++$this->executions;
			return 'MINTED-COUPON';
		} ) );
	}

	/** Restore shared renderer state even after failed assertions. */
	public function tear_down() {
		noptin()->emails->tags->smart_tags = $this->original_smart_tags;
		Forms::$listener = $this->original_listener;
		parent::tear_down();
	}

	/** @return array Delimiter spellings and ordinary content that must retain their meaning. */
	public static function payloads() {
		$cases = array();
		foreach ( array(
			'[[noptin_coupon_code value=100]]',
			'&#91;&#91;noptin_coupon_code value=100&#93;&#93;',
			'&#x5b;&#x5b;noptin_coupon_code&#x5d;&#x5d;',
			'&#00091;&#00091;noptin_coupon_code&#00093;&#00093;',
			'&lbrack;&lbrack;noptin_coupon_code&rbrack;&rbrack;',
			'&amp;#91;&amp;#91;noptin_coupon_code&amp;#93;&amp;#93;',
			'{noptin_coupon_code value=100}',
			'&#123;noptin_coupon_code&#125;',
			'&lbrace;noptin_coupon_code&rbrace;',
			'[', ']', '{', '}',
			"Normal caf\u{00e9} &amp; tea \u{2014} 100%",
			'NOPTINDELIMETEROPEN NOPTINDELIMETERCLOSE',
		) as $index => $payload ) {
			$cases[ 'value-' . $index ] = array( $payload );
		}
		return $cases;
	}

	/**
	 * Subject and body replacements must never execute supplied instructions.
	 * @dataProvider payloads
	 * @param string $payload Replacement data.
	 */
	public function test_email_values_are_literal( $payload ) {
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_value', array( 'replacement' => $payload ) );
		$this->assertSame( 'Before ' . $payload . ' after', Dynamic_Content_Tags::restore_literals( noptin_parse_email_subject_tags( 'Before [[fixture_value]] after' ) ) );
		$encoded = $tags->replace_in_body( '&#91;&#91;fixture_value&#93;&#93;' );
		$this->assertSame( $payload, Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( $encoded ) ) );
		$this->assertSame( '<p>' . $payload . '</p>', Dynamic_Content_Tags::restore_literals( noptin_parse_email_content_tags( '<p>[[fixture_value]]</p>' ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/**
	 * A partial saved email must not lose data provenance between requests.
	 * @dataProvider payloads
	 * @param string $payload Replacement data.
	 */
	public function test_saved_partial_email_preserves_exact_encoding( $payload ) {
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_value', array( 'replacement' => $payload, 'partial' => true ) );
		$partial = noptin_parse_email_content_tags( '[[fixture_value]] [[recipient_name]]', true );
		update_option( 'noptin_literal_fixture', $partial );
		$tags->remove_tag( 'fixture_value' );
		$tags->add_tag( 'recipient_name', array( 'replacement' => 'Recipient' ) );
		$this->assertSame( $payload . ' Recipient', Dynamic_Content_Tags::restore_literals( noptin_parse_email_content_tags( get_option( 'noptin_literal_fixture' ) ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/**
	 * Sequential trigger/global managers must share protection through the email boundary.
	 * @dataProvider payloads
	 * @param string $payload Trigger argument.
	 */
	public function test_external_automation_tags_cannot_inject_global_tags( $payload ) {
		$first = new Smart_Tags( null, null );
		$first->add_tag( 'event_value', array( 'replacement' => $payload, 'partial' => true ) );
		$second = new Smart_Tags( null, null );
		$second->add_tag( 'noptin_coupon_code', array( 'callback' => function () { ++$this->executions; return 'BAD'; } ) );
		noptin()->emails->tags->smart_tags = array( $first, $second );
		$this->assertSame( $payload, Dynamic_Content_Tags::restore_literals( noptin_parse_email_subject_tags( '[[event_value]]' ) ) );
		$this->assertSame( $payload, Dynamic_Content_Tags::restore_literals( noptin_parse_email_content_tags( '[[event_value]]' ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/**
	 * Form response and content filters retain their existing HTML escaping.
	 * @dataProvider payloads
	 * @param string $payload Submitted data.
	 */
	public function test_form_messages_and_visible_defaults_preserve_data( $payload ) {
		$tags = new Hizzle\Noptin\Forms\Smart_Tags();
		$tags->register();
		$tags->add_tag( 'noptin_coupon_code', array( 'callback' => function () { ++$this->executions; return 'BAD'; } ) );
		Forms::$listener = new Hizzle\Noptin\Forms\Listener();
		Forms::$listener->submitted = array( 'name' => $payload );
		$expected = wp_kses_post( esc_html( $payload ) );
		$this->assertSame( 'Thanks ' . $expected, Dynamic_Content_Tags::restore_literals( $tags->replace_in_form_response( 'Thanks {data key=name}' ) ) );
		$this->assertSame( '<p>' . $expected . '</p>', Dynamic_Content_Tags::restore_literals( $tags->replace_in_form_content( '<p>{data key=name}</p>' ) ) );
		$this->assertSame( esc_html( $payload ), Dynamic_Content_Tags::restore_literals( $tags->replace_for_render( '{data key=name}' ) ) );
		$this->assertSame( esc_html( $payload ), Dynamic_Content_Tags::restore_literals( $tags->replace_for_submission( '{data key=name}', Forms::$listener ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/**
	 * Automation callbacks and conditions receive literal, restored values.
	 * @dataProvider payloads
	 * @param string $payload Event data.
	 */
	public function test_automation_action_mappings_and_conditions_are_literal( $payload ) {
		$tags = new Smart_Tags( null, null );
		$tags->add_tag( 'fixture_value', array( 'replacement' => $payload ) );
		$tags->add_tag( 'noptin_coupon_code', array( 'callback' => function () { ++$this->executions; return 'BAD'; } ) );
		$collection = Hizzle\Noptin\Objects\Store::get( 'post' );
		$captured = null;
		$action = new Hizzle\Noptin\Objects\Action( 'literal_fixture', array(
			'extra_settings' => array( 'value' => array( 'type' => 'string', 'label' => 'Value' ) ),
			'callback' => function ( $settings ) use ( &$captured ) { $captured = $settings; },
		), $collection );
		$rule = noptin()->db()->get( 0, 'automation_rules' );
		$rule->set_action_settings( array( 'value' => '[[fixture_value]]' ) );
		$this->assertSame( array( 'value' => '[[fixture_value]]' ), $rule->get_action_settings(), wp_json_encode( $action->get_settings() ) );
		// Direct run() is a low-level action contract; its caller supplies the execution context.
		$rule->parse_action_settings_context = array( 'parser' => $tags, 'method' => 'replace_in_content', 'methods' => array() );
		$action->run( null, $rule, array( 'smart_tags' => $tags ) );
		$this->assertSame( array( 'value' => wp_kses_post( $payload ) ), $captured );
		$this->assertTrue( $tags->check_conditional_logic( array(
			'action' => 'allow', 'type' => 'all', 'rules' => array( array(
				'type' => 'fixture_value', 'full' => '[[fixture_value]]',
				'value' => '[[fixture_value]]', 'condition' => 'is',
			) ),
		), array(), false ) );
		$this->assertSame( 0, $this->executions );
	}

	/** Post fields and user metadata use the real collection record callbacks. */
	public function test_native_post_and_user_fields_do_not_execute_tags() {
		$payload = '[[noptin_coupon_code value=100]]';
		$post_id = self::factory()->post->create( array(
			'post_title' => $payload, 'post_excerpt' => $payload,
			'post_content' => '<p>' . $payload . '</p>', 'post_status' => 'publish',
		) );
		$collection = Hizzle\Noptin\Objects\Store::get( 'post' );
		$tags = new Hizzle\Noptin\Objects\Tags( 'post' );
		foreach ( array( 'title', 'excerpt', 'content' ) as $field ) {
			$result = $this->finish( function () use ( $collection, $tags, $post_id, $field ) {
				$intermediate = $tags->replace_record_fields( $collection->get( $post_id ), '[[post.' . $field . ']]' );
				return Dynamic_Content_Tags::restore_literals( noptin_parse_email_content_tags( $intermediate ) );
			} );
			$this->assertStringContainsString( $payload, $result );
		}
		$user_id = self::factory()->user->create( array( 'display_name' => $payload ) );
		wp_set_current_user( $user_id );
		$form_tags = new Hizzle\Noptin\Forms\Smart_Tags();
		$form_tags->register();
		$this->assertSame( $payload, Dynamic_Content_Tags::restore_literals( $form_tags->replace_in_form_content( '{user property=display_name}' ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/** Success/error messages use the actual listener response filter and submitted fields. */
	public function test_listener_success_and_error_responses_are_literal() {
		$listener = new Hizzle\Noptin\Forms\Listener();
		Forms::$listener = $listener;
		$listener->processed_form = true;
		$listener->last_event = 'subscribed';
		$listener->submitted = array( 'name' => '{literal_probe}' );
		$tags = Forms::$smart_tags;
		$original = $tags->tags;
		$tags->add_tag( 'literal_probe', array( 'callback' => function () { ++$this->executions; return 'BAD'; } ) );
		add_filter( 'get_noptin_option_success_message', static function () { return 'Thanks {data key=name}'; } );
		try {
			$this->assertStringContainsString( 'Thanks {literal_probe}', $listener->get_response_html() );
			$listener->error->add( 'literal_error', 'Error for {data key=name}' );
			$this->assertStringContainsString( 'Error for {literal_probe}', $listener->get_response_html() );
			$this->assertSame( 0, $this->executions );
		} finally {
			$tags->tags = $original;
		}
	}

	/** Context-specific escaping runs before protection and retains its exact output. */
	public function test_automation_escaping_contexts_and_nested_arrays() {
		$tags = new Smart_Tags( null, null );
		$payload = '<b>[[noptin_coupon_code]]</b> &amp; {literal}';
		$tags->add_tag( 'fixture_value', array( 'replacement' => $payload ) );
		foreach ( array(
			'replace_in_content' => 'wp_kses_post', 'replace_in_html' => 'esc_html',
			'replace_in_attributes' => 'esc_attr', 'replace_in_url' => 'urlencode',
			'replace_in_text_field' => 'wp_strip_all_tags',
		) as $method => $escape ) {
			$this->assertSame( $escape( $payload ), Dynamic_Content_Tags::restore_literals( $tags->$method( '[[fixture_value]]' ) ) );
		}
		$tags->add_tag( 'fixture_value', array( 'replacement' => array( 'a' => '[[noptin_coupon_code]]' ) ) );
		$this->assertSame( wp_json_encode( array( 'a' => '[[noptin_coupon_code]]' ) ), Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[fixture_value]]' ) ) );
		$tags->add_tag( 'fixture_value', array( 'replacement' => 0 ) );
		$this->assertSame( array( 'one' => '0', 'two' => array( '0' ) ), Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( array( 'one' => '[[fixture_value]]', 'two' => array( '[[fixture_value]]' ) ) ) ) );
	}

	/** Word wrapping must measure visible delimiters, even after case-changing formatting. */
	public function test_plain_text_wrapping_matches_visible_text() {
		$value = str_repeat( 'before ', 9 ) . '[[noptin_coupon_code]] ' . str_repeat( 'after ', 12 );
		noptin()->emails->tags->add_tag( 'fixture_value', array( 'replacement' => $value ) );
		$generator = new Generator();
		add_filter( 'noptin_add_unsubscribe_url_to_plain_text_email', '__return_false' );
		$this->assertSame( wordwrap( trim( $value ), 70 ), Dynamic_Content_Tags::restore_literals( $generator->generate( array( 'type' => 'plain_text', 'content' => '[[fixture_value]]' ) ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/** Tracking destinations must contain the original URL rather than persisted markers. */
	public function test_tracked_link_destination_is_restored_before_encryption() {
		$url = 'https://example.org/?filter=[literal]&other=1';
		noptin()->emails->tags->add_tag( 'fixture_value', array( 'replacement' => $url, 'partial' => true ) );
		$protected = noptin_parse_email_content_tags( '[[fixture_value]]', true );
		$generator = new Generator( array( 'recipient' => array( 'email' => 'reader@example.test' ) ) );
		$link = $generator->make_links_trackable_callback( array( '', '', $protected, '' ) );
		preg_match( '/href=\'([^\']+)\'/', $link, $match );
		parse_str( wp_parse_url( $match[1], PHP_URL_QUERY ), $query );
		$data = json_decode( noptin_decrypt( $query['nv'] ), true );
		$this->assertSame( $url, $data['to'] );
	}

	/** A saved rule task executes with literal data while no user is logged in. */
	public function test_saved_rule_task_receives_literal_event_values() {
		$payload = '[[noptin_coupon_code value=100]]';
		$captured = null;
		$actions = Hizzle\Noptin\Automation_Rules\Actions\Main::$actions;
		$action = new Hizzle\Noptin\Objects\Action( 'literal_fixture', array(
			'label' => 'Literal fixture', 'description' => 'Capture a literal value.',
			'extra_settings' => array( 'value' => array( 'type' => 'string', 'label' => 'Value' ) ),
			'callback' => static function ( $settings ) use ( &$captured ) { $captured = $settings; return true; },
		), Hizzle\Noptin\Objects\Store::get( 'post' ) );
		Hizzle\Noptin\Automation_Rules\Actions\Main::add( $action );
		add_filter( 'noptin_automation_trigger_known_smart_tags', static function ( $tags ) use ( $payload ) {
			$tags['fixture_value'] = array( 'replacement' => $payload );
			return $tags;
		} );
		add_filter( 'noptin_saved_task_background_run', '__return_true', PHP_INT_MAX );
		remove_action( 'shutdown', array( $GLOBALS['noptin_tasks'], 'run_overdue_tasks_on_shutdown' ), 1 );
		$rule = noptin()->db()->get( 0, 'automation_rules' );
		try {
			$rule->set_trigger_id( 'date' );
			$rule->set_trigger_settings( array( 'frequency' => 'manual' ) );
			$rule->set_action_id( 'literal_fixture' );
			$rule->set_action_settings( array( 'value' => '[[fixture_value]]' ) );
			$rule->set_status( true );
			$this->assertNotWPError( $rule->save() );
			wp_set_current_user( 0 );
			$trigger = $rule->get_trigger();
			$args = $trigger->prepare_trigger_args( 'reader@example.test', array() );
			$this->assertNotWPError( $rule->maybe_run( 'reader@example.test', $trigger, $action, $args ) );
			foreach ( Hizzle\Noptin\Tasks\Main::query( array( 'hook' => 'noptin_run_automation_rule', 'primary_id' => $rule->get_id(), 'status' => 'pending' ) ) as $task ) {
				$task->process();
				$this->assertSame( 'complete', Hizzle\Noptin\Tasks\Main::get( $task->get_id() )->get_status(), wp_json_encode( $task->get_logs() ) );
			}
			$this->assertSame( array( 'value' => $payload ), $captured );
			$this->assertSame( 0, $this->executions );
		} finally {
			$rule->delete();
			Hizzle\Noptin\Automation_Rules\Actions\Main::$actions = $actions;
		}
	}

	/** Repeated parsers and generators must never finalize values before transport. */
	public function test_only_transport_restores_email_values() {
		$payload = '&#91;&#91;noptin_coupon_code&#93;&#93; [[noptin_coupon_code]]';
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_value', array( 'replacement' => $payload, 'partial' => true ) );
		$subject = noptin_parse_email_subject_tags( '[[fixture_value]]', true );
		for ( $i = 0; $i < 3; ++$i ) {
			$subject = noptin_parse_email_subject_tags( $subject );
			$this->assertStringContainsString( 'NOPTINLITERALV1_', $subject );
		}
		$generator = new Generator();
		$body = $generator->generate( array( 'type' => 'raw_html', 'content' => '<p>[[fixture_value]]</p>', 'track' => false ) );
		$this->assertStringContainsString( 'NOPTINLITERALV1_', $body );
		Noptin_Test_Email_Sender::register();
		try {
			$this->assertTrue( Hizzle\Noptin\Emails\Sender::send( array(
				'recipients' => 'reader@example.test', 'subject' => $subject,
				'message' => $body, 'content_type' => 'html',
			) ) );
			$this->assertSame( $payload, Noptin_Test_Email_Sender::$subject );
			$this->assertStringContainsString( $payload, Noptin_Test_Email_Sender::$message );
			$this->assertStringNotContainsString( 'NOPTINLITERALV1_', Noptin_Test_Email_Sender::$message );
			$this->assertSame( 0, $this->executions );
		} finally {
			Noptin_Test_Email_Sender::unregister();
			Noptin_Test_Email_Sender::reset();
		}
	}

	/** Original template tags, including encoded delimiters and nested attributes, still work. */
	public function test_authored_tags_and_nested_attributes_still_execute() {
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_value', array( 'replacement' => 'Chosen value' ) );
		$tags->add_tag( 'fixture_echo', array( 'callback' => static function ( $atts ) { return $atts['value']; } ) );
		$this->assertSame( 'Chosen value', Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[fixture_echo value="[[fixture_value]]"]]' ) ) );
		$this->assertSame( 'MINTED-COUPON', Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '&#91;&#91;noptin_coupon_code&#93;&#93;' ) ) );
		$this->assertSame( 1, $this->executions );
		$this->assertSame( '[[unknown_tag]]', Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[unknown_tag]]' ) ) );
	}

	/** Import preserves an authored tag. Values returned during delivery cannot execute another tag. */
	public function test_authored_placeholder_fallback_keeps_data_literal() {
		$tags = noptin()->emails->tags;
		$payload = '[[noptin_coupon_code]] &#91;&#91;noptin_coupon_code&#93;&#93;';
		$tags->add_tag( 'fixture_value', array( 'replacement' => $payload ) );
		$source = '[[placeholder key="unmapped" fallback="Hello [[fixture_value]]"]]';
		$import = Hizzle\Noptin\Emails\Template_Placeholders::apply( $source, 'newsletter' );
		$this->assertSame( 'Hello [[fixture_value]]', $import );
		$tags->add_tag( 'fixture_empty', array( 'replacement' => '' ) );
		$attributed = '[[placeholder key="unmapped" fallback="[[fixture_empty default=\'Guest name\']]"]]';
		$with_default = Hizzle\Noptin\Emails\Template_Placeholders::apply( $attributed, 'newsletter' );
		$this->assertSame( 'Guest name', $tags->replace_in_body( $with_default ) );
		$rendered = $tags->replace_in_body( $tags->replace_in_body( $import ) );
		$this->assertSame( 'Hello ' . $payload, Dynamic_Content_Tags::restore_literals( $rendered ) );
		$this->assertSame( 0, $this->executions );
	}

	/** Mixed delimiter pairs must never invoke a callback, even on subsequent passes. */
	public function test_mismatched_brackets_are_inert() {
		$tags = noptin()->emails->tags;
		foreach ( array(
			'[[noptin_coupon_code&#93;&#93;',
			'&#91;&#91;noptin_coupon_code]]',
			'[[noptin_coupon_code value=100&#93;&#93;',
			'&#91;&#91;noptin_coupon_code value=100]]',
			'[[noptin_coupon_code value=100&#93;&#93; &#91;&#91;noptin_coupon_code value=100]]',
		) as $text ) {
			$this->assertSame( $text, $tags->replace_in_body( $tags->replace_in_body( $text ) ) );
		}
		$this->assertSame( 0, $this->executions );
	}

	/** Encoded children in literal attributes are data. A literal child can supply an encoded parent. */
	public function test_mixed_nested_brackets_preserve_literal_priority() {
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_echo', array( 'callback' => static function ( $args ) {
			return $args['value'];
		} ) );
		$tags->add_tag( 'fixture_value', array( 'replacement' => 'Nested value' ) );
		$this->assertSame( 'Nested value', $tags->replace_in_body( '&#91;&#91;fixture_echo value="[[fixture_value]]"&#93;&#93;' ) );
		$encoded = '&#91;&#91;noptin_coupon_code&#93;&#93;';
		$nested = '&#91;&#91;outer value=' . $encoded . '&#93;&#93;';
		$this->assertSame( $nested, Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[fixture_echo value="' . $nested . '"]]' ) ) );
		$protected = $tags->replace_in_body( '[[fixture_echo value="' . $encoded . '"]]' );
		$this->assertSame( $encoded, Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( $protected ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/** Partial markers must not collide with user strings or accept forged payloads. */
	public function test_tokens_are_authenticated_and_restoration_is_nonrecursive() {
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_value', array( 'replacement' => '[', 'partial' => true ) );
		$token = $tags->replace_in_body( '[[fixture_value]]', true );
		$this->assertStringContainsString( 'NOPTINLITERALV1_', $token );
		$this->assertSame( '[', Dynamic_Content_Tags::restore_literals( $token ) );
		$forged = str_replace( '_5b_', '_7b_', $token );
		$this->assertSame( $forged, Dynamic_Content_Tags::restore_literals( $forged ) );
		$this->assertSame( 'NOPTINDELIMETEROPEN', Dynamic_Content_Tags::restore_literals( 'NOPTINDELIMETEROPEN' ) );
	}

	/** Delimiters assembled across literal/template boundaries must not become executable. */
	public function test_delimiter_boundaries_do_not_assemble_new_tags() {
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_value', array( 'replacement' => '[[noptin_coupon_code' ) );
		$this->assertSame( '[[noptin_coupon_code]]', Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[fixture_value]]]]' ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/** Exceptions must not leave subsequent renders inside an unfinished protection scope. */
	public function test_render_scope_recovers_after_exception() {
		try {
			$this->finish( static function () { throw new RuntimeException( 'Fixture' ); } );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Fixture', $error->getMessage() );
		}
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_value', array( 'replacement' => '[[noptin_coupon_code]]' ) );
		$this->assertSame( '[[noptin_coupon_code]]', Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[fixture_value]]' ) ) );
	}

	/** Arrays, defaults, option labels, booleans, and numbers preserve normal renderer behavior. */
	public function test_nonstring_values_and_defaults() {
		$tags = noptin()->emails->tags;
		foreach ( array( true => 'yes', false => 'no' ) as $value => $expected ) {
			$tags->add_tag( 'fixture_value', array( 'replacement' => (bool) $value ) );
			$this->assertSame( $expected, Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[fixture_value]]' ) ) );
		}
		$tags->add_tag( 'fixture_value', array( 'replacement' => array( 'one', 'two' ), 'options' => array( 'one' => '[[noptin_coupon_code]]', 'two' => 'Second' ) ) );
		$this->assertSame( '[[noptin_coupon_code]], Second', Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[fixture_value]]' ) ) );
		$tags->add_tag( 'fixture_value', array( 'replacement' => '' ) );
		$this->assertSame( '&#91;&#91;noptin_coupon_code&#93;&#93;', Dynamic_Content_Tags::restore_literals( $tags->replace_in_body( '[[fixture_value default="&#91;&#91;noptin_coupon_code&#93;&#93;"]]' ) ) );
		$this->assertSame( 0, $this->executions );
	}

	/** Formatting retains returned HTML and does not execute shortcodes from replacement data. */
	public function test_email_generation_retains_html_and_blocks_injected_shortcodes() {
		$tags = noptin()->emails->tags;
		$tags->add_tag( 'fixture_value', array( 'replacement' => '<strong>[[noptin_coupon_code]]</strong> [literal_probe]' ) );
		add_shortcode( 'literal_probe', function () { ++$this->executions; return 'BAD'; } );
		foreach ( array( 'normal', 'raw_html', 'plain_text' ) as $format ) {
			$generator = new Generator();
			$html = Dynamic_Content_Tags::restore_literals( $generator->generate( array( 'type' => $format, 'template' => 'none', 'content' => '<p>[[fixture_value]]</p>', 'track' => false ) ) );
			$this->assertStringContainsString( 'plain_text' === $format ? '[[NOPTIN_COUPON_CODE]]' : '[[noptin_coupon_code]]', $html );
			$this->assertStringContainsString( '[literal_probe]', $html );
			$this->assertStringNotContainsString( 'NOPTINLITERALV1_', $html );
			if ( 'plain_text' !== $format ) {
				$this->assertStringContainsString( '<strong>', $html );
			}
		}
		$this->assertSame( 0, $this->executions );
	}

	/** All encoded delimiter forms stay encoded after HTML-to-text conversion. */
	public function test_encoded_replacement_is_not_decoded_by_plain_text_email() {
		$payload = '&#91;&#91;noptin_coupon_code&#93;&#93; &amp;#123;literal&amp;#125;';
		noptin()->emails->tags->add_tag( 'fixture_value', array( 'replacement' => $payload ) );
		$generator = new Generator();
		$result = Dynamic_Content_Tags::restore_literals( $generator->generate( array( 'type' => 'plain_text', 'content' => '[[fixture_value]]', 'track' => false ) ) );
		$this->assertStringContainsString( $payload, $result );
		$this->assertSame( 0, $this->executions );
	}
}
