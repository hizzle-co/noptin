<?php
/** Form parsers retain literal protection until their output or data consumer. */
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Core\Dynamic_Content_Tags;
use Hizzle\Noptin\Forms\Listener;
use Hizzle\Noptin\Forms\Main as Forms;
use Hizzle\Noptin\Forms\Renderer;
use Hizzle\Noptin\Forms\Smart_Tags;

/** Exercise real form output, filters, shortcodes, redirects, and field consumers. */
class Test_Form_Literal_Boundaries extends Noptin_Regression_Test_Case {
	private $previous_tags;
	private $previous_listener;
	private $executions;
	private $payload = '{boundary_danger} [boundary_probe] &#091;encoded&#093;';

	/** Isolate form tag registrations and install side-effecting probe callbacks. */
	public function set_up() {
		parent::set_up();
		$this->previous_tags = Forms::$smart_tags;
		$this->previous_listener = Forms::$listener;
		remove_filter( 'noptin_form_text', array( $this->previous_tags, 'replace_in_form_content' ) );
		remove_filter( 'noptin_form_response_html', array( $this->previous_tags, 'replace_in_form_response' ) );
		remove_filter( 'noptin_form_redirect_url', array( $this->previous_tags, 'replace_in_url' ) );
		Forms::$smart_tags = new Smart_Tags();
		Forms::$smart_tags->register();
		Forms::$listener = new Listener();
		$this->executions = 0;
		Forms::$smart_tags->add_tag( 'boundary_value', array( 'replacement' => $this->payload ) );
		Forms::$smart_tags->add_tag( 'boundary_danger', array( 'callback' => function () { ++$this->executions; return 'BAD'; } ) );
		add_shortcode( 'boundary_probe', function () { ++$this->executions; return 'BAD'; } );
	}

	/** Restore the shared form objects; the parent restores registered hooks and shortcodes. */
	public function tear_down() {
		Forms::$smart_tags = $this->previous_tags;
		Forms::$listener = $this->previous_listener;
		parent::tear_down();
	}

	/** Parser entry points must not expose literal syntax to another interpreter. */
	public function test_parser_methods_leave_replacements_protected() {
		$tags = Forms::$smart_tags;
		// WordPress may canonicalize numeric entities in HTML while raw field data stays exact.
		$html_payload = wp_kses_post( $this->payload );
		$outputs = array(
			array( $tags->replace_in_form_content( '{boundary_value}' ), $html_payload ),
			array( $tags->replace_in_form_response( '{boundary_value}' ), $html_payload ),
			array( $tags->replace_for_render( '{boundary_value}' ), $this->payload ),
			array( $tags->replace_for_submission( '{boundary_value}', Forms::$listener ), $this->payload ),
		);
		foreach ( $outputs as list( $output, $expected ) ) {
			$this->assertStringContainsString( 'NOPTINLITERALV1_', $output );
			$this->assertSame( $expected, Dynamic_Content_Tags::restore_literals( $tags->replace_in_form_content( $output ) ) );
		}
		$this->assertSame( 0, $this->executions );
	}

	/** Late filters can parse again; only shortcodes authored in the template execute. */
	public function test_text_restores_after_filters_and_shortcodes() {
		add_filter( 'noptin_form_text', function ( $text ) {
			$this->assertStringContainsString( 'NOPTINLITERALV1_', $text );
			return Forms::$smart_tags->replace_in_form_content( $text );
		}, 20 );
		$authored = 0;
		add_shortcode( 'boundary_authored', static function () use ( &$authored ) { ++$authored; return 'Authored'; } );
		$format = new ReflectionMethod( Renderer::class, 'format_text' );
		$format->setAccessible( true );
		$this->assertSame( 'Authored ' . wp_kses_post( $this->payload ), $format->invoke( null, '[boundary_authored] {boundary_value}' ) );
		$this->assertSame( 1, $authored );
		$this->assertSame( 0, $this->executions );
	}

	/** Response HTML and JSON finalize after all response filters have finished. */
	public function test_success_error_and_nested_response_outputs_are_literal() {
		$listener = Forms::$listener;
		$listener->processed_form = true;
		$listener->last_event = 'subscribed';
		$listener->cached = array( 'success' => 'Thanks {boundary_value}' );
		$html_payload = wp_kses_post( $this->payload );
		add_filter( 'noptin_form_response_html', function ( $html ) {
			$this->assertStringContainsString( 'NOPTINLITERALV1_', $html );
			return Forms::$smart_tags->replace_in_form_response( $html );
		}, 20 );
		$this->assertStringContainsString( 'Thanks ' . $html_payload, $listener->get_response_html() );
		$this->assertStringContainsString( $html_payload, $listener->get_response_json()['data']['msg'] );
		$format = new ReflectionMethod( Renderer::class, 'format_text' );
		$format->setAccessible( true );
		$this->assertStringContainsString( $html_payload, $format->invoke( null, '{response}' ) );
		$listener->error->add( 'boundary_error', 'Error {boundary_value}' );
		$this->assertStringContainsString( 'Error ' . $html_payload, $listener->get_response_html() );
		$this->assertStringNotContainsString( 'NOPTINLITERALV1_', $listener->get_response_json()['data'] );
		$this->assertSame( 0, $this->executions );
	}

	/** Redirect filters can add protected data that is finalized only on return. */
	public function test_redirect_restores_after_all_filters() {
		$listener = Forms::$listener;
		$listener->cached = array( 'subscribeAction' => 'redirect', 'redirectUrl' => 'https://example.test/thanks/' );
		add_filter( 'noptin_form_redirect_url', static function ( $url ) {
			return $url . Forms::$smart_tags->replace_for_render( '{boundary_value}' );
		}, 20 );
		add_filter( 'noptin_form_redirect_url', function ( $url ) {
			$this->assertStringContainsString( 'NOPTINLITERALV1_', $url );
			return Forms::$smart_tags->replace_in_form_content( $url );
		}, 30 );
		$this->assertSame( 'https://example.test/thanks/' . $this->payload, $listener->get_redirect_url() );
		$this->assertSame( 0, $this->executions );
	}

	/** Visible defaults remain protected through hooks and become literal input values. */
	public function test_visible_field_defaults_are_finalized_by_input_rendering() {
		$defaults = new ReflectionMethod( Renderer::class, 'get_default_shortcode_atts' );
		$defaults->setAccessible( true );
		$args = $defaults->invoke( null );
		$args['fields'] = array( array( 'type' => 'first_name', 'default_value' => '{boundary_value}' ) );
		$args['html_id'] = 'boundary_form';
		add_action( 'before_output_noptin_form_field', function ( $field ) {
			$this->assertStringContainsString( 'NOPTINLITERALV1_', $field['value'] );
		} );
		$fields = new ReflectionMethod( Renderer::class, 'display_fields' );
		$fields->setAccessible( true );
		ob_start();
		try { $fields->invoke( null, $args, false ); $html = ob_get_contents(); } finally { ob_end_clean(); }
		$this->assertStringContainsString( 'value="' . esc_attr( $this->payload ) . '"', $html );
		$this->assertStringNotContainsString( 'NOPTINLITERALV1_', $html );
		$this->assertSame( 0, $this->executions );
	}

	/** Hidden defaults become literal data before validation/storage consumes the submission. */
	public function test_hidden_field_defaults_are_finalized_for_submission() {
		$listener = Forms::$listener;
		$listener->cached = array( 'fields' => array( array( 'type' => 'first_name', 'hidden' => true, 'default_value' => '{boundary_value}' ) ) );
		$listener->get_fields_for_request();
		$this->assertSame( $this->payload, $listener->get_field_value( 'first_name' ) );
		$this->assertSame( 0, $this->executions );
	}
}
