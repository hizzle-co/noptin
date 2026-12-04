<?php
/** Regression coverage for execution-scoped action settings. */
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';
/** Inspect the execution context without persisting an action result. */
class Noptin_Settings_Context_Action extends Hizzle\Noptin\Automation_Rules\Actions\Action {
	/** @var callable Test observer. */
	public $observer;
	/** @inheritdoc */
	public function get_id() { return 'settings_context_fixture'; }
	/** @inheritdoc */
	public function get_name() { return 'Settings context fixture'; }
	/** @inheritdoc */
	public function get_description() { return 'Inspect settings.'; }
	/** @inheritdoc */
	public function can_run( $subject, $rule, $args ) { call_user_func( $this->observer, $rule ); return false; }
	/** @inheritdoc */
	public function run( $subject, $rule, $args ) { return true; }
}
/** Settings stay raw outside execution and are cached only inside one invocation. */
class Test_Action_Settings_Context extends Noptin_Regression_Test_Case {
	/** Cache, recursion, raw data, unrelated rules, and successive event values. */
	public function test_context_resolves_once_and_preserves_raw_settings() {
		$rule = noptin()->db()->get( 0, 'automation_rules' );
		$raw = array( 'value' => '[[fixture_value]]', 'nested' => array( 'key' => '[[fixture_value]]', 'number' => 7, 'bool' => false ) );
		$rule->set_action_settings( $raw );
		$other = noptin()->db()->get( 0, 'automation_rules' );
		$other->set_action_settings( $raw );
		$count = 0;
		$value = '[[literal]]';
		$parser = new Hizzle\Noptin\Automation_Rules\Smart_Tags( null, null );
		$parser->add_tag( 'fixture_value', array( 'callback' => static function () use ( &$count, &$value ) { ++$count; return $value; } ) );
		$action = new Noptin_Settings_Context_Action();
		$action->observer = function ( $active ) use ( $rule, $other, $raw, &$count, &$value ) {
			$this->assertSame( $raw, $active->get_data()['action_settings'] );
			$this->assertSame( 0, $count, 'Editor data must not evaluate settings.' );
			$this->assertSame( $value, $active->get_action_setting( 'value' ) );
			$resolved = $active->get_action_settings();
			$this->assertSame( 2, $count );
			$this->assertSame( $value, $resolved['nested']['key'] );
			$this->assertSame( 7, $resolved['nested']['number'] );
			$this->assertFalse( $resolved['nested']['bool'] );
			$this->assertSame( $raw, $active->get_action_settings( 'edit' ) );
			$this->assertSame( $raw, $other->get_action_settings() );
		};
		$action->maybe_run( 'reader@example.test', $rule, array( 'smart_tags' => $parser ) );
		$this->assertNull( $rule->parse_action_settings_context );
		$this->assertSame( $raw, $rule->get_action_settings() );
		$value = 'Second event'; $count = 0;
		$action->maybe_run( 'reader@example.test', $rule, array( 'smart_tags' => $parser ) );
	}
	/** Nested invocations restore the outer cache, including on exception. */
	public function test_nested_context_and_exception_cleanup() {
		$rule = noptin()->db()->get( 0, 'automation_rules' );
		$rule->set_action_settings( array( 'value' => '[[fixture_value]]' ) );
		$outer = new Hizzle\Noptin\Automation_Rules\Smart_Tags( null, null );
		$outer->add_tag( 'fixture_value', array( 'replacement' => 'Outer' ) );
		$inner = new Hizzle\Noptin\Automation_Rules\Smart_Tags( null, null );
		$inner->add_tag( 'fixture_value', array( 'replacement' => 'Inner' ) );
		$nested = new Noptin_Settings_Context_Action();
		$nested->observer = function ( $active ) { $this->assertSame( 'Inner', $active->get_action_setting( 'value' ) ); throw new RuntimeException( 'Fixture' ); };
		$action = new Noptin_Settings_Context_Action();
		$action->observer = function ( $active ) use ( $nested, $inner ) {
			$this->assertSame( 'Outer', $active->get_action_setting( 'value' ) );
			try { $nested->maybe_run( 'reader@example.test', $active, array( 'smart_tags' => $inner ) ); } catch ( RuntimeException $error ) { $this->assertSame( 'Fixture', $error->getMessage() ); }
			$this->assertSame( 'Outer', $active->get_action_setting( 'value' ) );
		};
		$action->maybe_run( 'reader@example.test', $rule, array( 'smart_tags' => $outer ) );
		$this->assertNull( $rule->parse_action_settings_context );
	}
	/** Settings edits invalidate the cache; template actions explicitly opt out. */
	public function test_cache_invalidation_and_email_optout() {
		$rule = noptin()->db()->get( 0, 'automation_rules' );
		$rule->set_action_settings( array( 'value' => '[[fixture_value]]' ) );
		$parser = new Hizzle\Noptin\Automation_Rules\Smart_Tags( null, null );
		$parser->add_tag( 'fixture_value', array( 'replacement' => 'Resolved' ) );
		$action = new Noptin_Settings_Context_Action();
		$action->observer = function ( $active ) {
			$this->assertSame( 'Resolved', $active->get_action_setting( 'value' ) );
			$active->set_action_settings( array( 'value' => 'New [[fixture_value]]' ) );
			$this->assertSame( 'New Resolved', $active->get_action_setting( 'value' ) );
		};
		$action->maybe_run( 'reader@example.test', $rule, array( 'smart_tags' => $parser ) );
		$action->parse_action_settings = false;
		$action->observer = function ( $active ) { $this->assertNull( $active->parse_action_settings_context ); $this->assertSame( 'New [[fixture_value]]', $active->get_action_setting( 'value' ) ); };
		$action->maybe_run( 'reader@example.test', $rule, array( 'smart_tags' => $parser ) );
	}
	/** JSON is decoded before substitution, so field data cannot break JSON syntax. */
	public function test_json_values_are_decoded_before_replacement() {
		$rule = noptin()->db()->get( 0, 'automation_rules' );
		$raw = array( 'json' => '{"key":"[[fixture_value]]","list":["[[fixture_value]]",7,false,null]}', 'number' => '42', 'bool' => 'false', 'nil' => 'null', 'invalid' => '{invalid [[fixture_value]]', 'empty_object' => '{}', 'empty_array' => '[]', 'json_string' => '"[[fixture_value]]"', 'float_json' => '1.0', 'native' => array( true, false, 42, 1.5, null, '42', 'false', '[[fixture_value]]' ) );
		$rule->set_action_settings( $raw );
		$parser = new Hizzle\Noptin\Automation_Rules\Smart_Tags( null, null );
		$literal = 'A "quoted" value [[must_stay_literal]]';
		$parser->add_tag( 'fixture_value', array( 'replacement' => $literal ) );
		$action = new Noptin_Settings_Context_Action();
		$action->observer = function ( $active ) use ( $raw, $literal ) {
			$settings = $active->get_action_settings();
			$this->assertSame( array( 'key' => $literal, 'list' => array( $literal, 7, false, null ) ), json_decode( $settings['json'], true ) );
			$this->assertSame( '42', $settings['number'] );
			$this->assertSame( 'false', $settings['bool'] );
			$this->assertSame( 'null', $settings['nil'] );
			$this->assertIsString( $settings['json'] );
			$this->assertSame( '{}', $settings['empty_object'] );
			$this->assertSame( '[]', $settings['empty_array'] );
			$this->assertSame( $literal, json_decode( $settings['json_string'] ) );
			$this->assertSame( '1.0', $settings['float_json'] );
			$this->assertSame( array( true, false, 42, 1.5, null, '42', 'false', $literal ), $settings['native'] );
			$this->assertSame( '{invalid ' . $literal, $settings['invalid'] );
			$this->assertSame( $raw, $active->get_action_settings( 'edit' ) );
		};
		$action->maybe_run( 'reader@example.test', $rule, array( 'smart_tags' => $parser ) );
	}

	/** Exercise remote finalization without any API transport or provider credentials. */
	public function test_remote_campaign_finalization_preserves_literal_data() {
		$sender_file = dirname( __DIR__, 3 ) . '/noptin-connections/library/template/src/Email_Sender.php';
		// The standalone plugin CI checkout does not include the optional connections library.
		if ( ! is_file( $sender_file ) ) {
			$this->markTestSkipped( 'Remote campaign finalization requires the sibling noptin-connections library.' );
		}
		require_once $sender_file;
		$sender = new class extends Noptin\Connection\Email_Sender {
			/** @inheritdoc */
			public function register_sender( $senders ) { return $senders; }
			/** @inheritdoc */
			public function send_campaign( $campaign, $lists ) { return null; }
			/** @return string Final provider subject. */
			public function subject( $campaign ) { return $this->prepare_email_subject( $campaign ); }
		};
		$payload = '[[noptin_coupon_code]] &#91;literal&#93;';
		$executions = 0;
		noptin()->emails->tags->add_tag( 'fixture_value', array( 'replacement' => $payload ) );
		noptin()->emails->tags->add_tag( 'noptin_coupon_code', array( 'callback' => static function () use ( &$executions ) { ++$executions; return 'BAD'; } ) );
		$campaign = new Hizzle\Noptin\Emails\Email( array( 'subject' => '[[fixture_value]]', 'content' => '<p>[[fixture_value]]</p>', 'options' => array( 'email_type' => 'raw_html', 'content_raw_html' => '<p>[[fixture_value]]</p>' ) ) );
		$this->assertSame( $payload, $sender->subject( $campaign ) );
		$this->assertStringContainsString( $payload, $sender->generate_email_content( $campaign ) );
		$this->assertSame( 0, $executions );
	}

	/** HTML fields escape replacement data while retaining the authored HTML template. */
	public function test_field_specific_html_escaping() {
		$rule = noptin()->db()->get( 0, 'automation_rules' );
		$rule->set_action_settings( array( 'text' => '<b>Template</b> [[fixture_value]]' ) );
		$parser = new Hizzle\Noptin\Automation_Rules\Smart_Tags( null, null );
		$parser->add_tag( 'fixture_value', array( 'replacement' => '<i>Untrusted</i> [[literal]]' ) );
		$action = new Noptin_Settings_Context_Action();
		$action->action_settings_parsers = array( 'text' => 'replace_in_html' );
		$action->observer = function ( $active ) { $this->assertSame( '<b>Template</b> &lt;i&gt;Untrusted&lt;/i&gt; [[literal]]', $active->get_action_setting( 'text' ) ); };
		$action->maybe_run( 'reader@example.test', $rule, array( 'smart_tags' => $parser ) );
	}

	/** A save during execution persists templates, never resolved event values. */
	public function test_saving_during_execution_keeps_raw_settings() {
		$actions = Hizzle\Noptin\Automation_Rules\Actions\Main::$actions;
		$action = new Noptin_Settings_Context_Action();
		Hizzle\Noptin\Automation_Rules\Actions\Main::add( $action );
		$rule = noptin()->db()->get( 0, 'automation_rules' );
		$raw = array( 'value' => '[[fixture_value]]' );
		try {
			$rule->set_trigger_id( 'date' );
			$rule->set_trigger_settings( array( 'frequency' => 'manual' ) );
			$rule->set_action_id( $action->get_id() );
			$rule->set_action_settings( $raw );
			$this->assertNotWPError( $rule->save() );
			$parser = new Hizzle\Noptin\Automation_Rules\Smart_Tags( null, null );
			$parser->add_tag( 'fixture_value', array( 'replacement' => 'Resolved event' ) );
			$action->observer = function ( $active ) use ( $raw ) {
				$this->assertSame( 'Resolved event', $active->get_action_setting( 'value' ) );
				$this->assertNotWPError( $active->save() );
				$stored = noptin_get_automation_rule( $active->get_id() );
				$this->assertSame( $raw, $stored->get_action_settings( 'edit' ) );
			};
			$action->maybe_run( 'reader@example.test', $rule, array( 'smart_tags' => $parser ) );
		} finally {
			$rule->delete();
			Hizzle\Noptin\Automation_Rules\Actions\Main::$actions = $actions;
		}
	}


}
