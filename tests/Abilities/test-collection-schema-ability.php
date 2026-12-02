<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Bind metadata fixtures to the real datastore permissions and schema builders. */
class Collection_Schema_Fixture_Controller extends Hizzle\Store\REST_Controller {
	/** @var Hizzle\Store\Collection Fixture collection. */
	private $fixture_collection;

	/** Bind the fixture without replacing Noptin's real store. @param Hizzle\Store\Collection $collection Fixture collection. */
	public function __construct( $collection ) {
		$this->fixture_collection = $collection;
		parent::__construct( $collection->get_namespace(), $collection->get_name() );
	}

	/** Get the current fixture. @return Hizzle\Store\Collection */
	public function fetch_collection() {
		return $this->fixture_collection;
	}
}

/** Collection discovery is useful without record reads, value scans, or admin UI metadata. */
class Test_Collection_Schema_Ability extends Noptin_Regression_Test_Case {
	/** @var WP_Ability Collection discovery ability. */
	private $ability;
	/** @var Hizzle\Store\Collection Fixture collection. */
	private $collection;
	/** @var int Number of enum/suggestion resolutions. */
	private $value_lookups = 0;

	/** Register fresh fixture metadata and abilities without creating database tables. */
	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The WordPress Abilities API is required.' );
		}
		wp_get_ability( 'noptin/get-subscriber' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$items = new Hizzle\Store\Collection( 'noptin', array(
			'name' => 'schema_fixture_items', 'singular_name' => 'schema_fixture_item',
			'props' => array( 'id' => array( 'type' => 'BIGINT' ), 'name' => array( 'type' => 'VARCHAR' ) ),
		) );
		$this->collection = new Hizzle\Store\Collection( 'noptin', array(
			'name' => 'schema_fixture_records', 'singular_name' => 'schema_fixture_record',
			'hidden' => array( 'id', 'internal' ),
			'settings' => array( 'admin_only_setting' => 'must not appear' ),
			'labels' => array( 'abilities_schema_operation_description' => 'Inspect fixture metadata.' ),
			'joins' => array(
				'items' => array( 'collection' => 'noptin_schema_fixture_items', 'on' => 'item_id', 'type' => 'LEFT' ),
				'other_items' => array( 'collection' => 'noptin_schema_fixture_items', 'on' => 'items.id' ),
			),
			'props' => array(
				'id' => array( 'type' => 'BIGINT' ),
				'name' => array( 'type' => 'VARCHAR', 'length' => 120, 'nullable' => false, 'js_props' => array( 'component' => 'must not appear' ) ),
				'internal' => array( 'type' => 'VARCHAR', 'nullable' => false ),
				'item_id' => array( 'type' => 'BIGINT', 'nullable' => true ),
				'choice' => array( 'type' => 'VARCHAR', 'enum' => function () { ++$this->value_lookups; return array( 'Stored value with spaces' => 'Display label' ); } ),
				'tokens' => array( 'description' => 'Record tokens.', 'type' => 'TEXT', 'is_tokens' => true, 'is_meta_key' => true, 'is_meta_key_multiple' => true ),
				'date' => array( 'type' => 'DATE', 'nullable' => true ),
				'datetime' => array( 'type' => 'DATETIME', 'nullable' => true ),
				'computed' => array( 'type' => 'TEXT', 'is_dynamic' => true, 'readonly' => true, 'extra_rest_schema' => array( 'context' => array( 'edit' ) ) ),
			),
		) );
		$tokens = $this->collection->get_prop( 'tokens' );
		add_filter( $tokens->hook_prefix( 'token_suggestions' ), function () { ++$this->value_lookups; return array( 'Existing tag' ); } );
		$controllers = array( new Collection_Schema_Fixture_Controller( $items ), new Collection_Schema_Fixture_Controller( $this->collection ) );
		$builders = array();
		foreach ( $controllers as $controller ) {
			$reflection = new ReflectionClass( Hizzle\Store\Abilities::class );
			$builder = $reflection->newInstanceWithoutConstructor();
			$property = $reflection->getProperty( 'controller' );
			$property->setAccessible( true );
			$property->setValue( $builder, $controller );
			$builders[] = $builder;
		}
		$original = $GLOBALS['wp_filter']['wp_abilities_api_init'];
		$GLOBALS['wp_filter']['wp_abilities_api_init'] = new WP_Hook();
		foreach ( $builders as $builder ) {
			add_action( 'wp_abilities_api_init', array( $builder, 'register' ) );
		}
		try {
			do_action( 'wp_abilities_api_init' );
		} finally {
			$GLOBALS['wp_filter']['wp_abilities_api_init'] = $original;
		}
		$this->ability = wp_get_ability( 'noptin/get-schema-fixture-record-collection-schema' );
		$this->assertNotNull( $this->ability );
	}

	/** Unregister fixture abilities so their names can be reused safely. */
	public function tear_down() {
		if ( function_exists( 'wp_unregister_ability' ) ) {
			foreach ( array( 'record', 'item' ) as $single ) {
				foreach ( array( "get-schema-fixture-$single-collection-schema", "list-schema-fixture-{$single}s", "get-schema-fixture-$single", "delete-schema-fixture-$single", "create-schema-fixture-$single", "update-schema-fixture-$single", "aggregate-schema-fixture-{$single}s", "get-schema-fixture-$single-field-options" ) as $slug ) {
					if ( wp_has_ability( 'noptin/' . $slug ) ) wp_unregister_ability( 'noptin/' . $slug );
				}
			}
		}
		parent::tear_down();
	}

	/** Execute discovery and check both the handler and its declared output schema. @return array */
	private function discover() {
		$result = $this->ability->execute( array() );
		$this->assertNotWPError( $result );
		$this->assertTrue( rest_validate_value_from_schema( $result, $this->ability->get_output_schema() ) );
		return $result;
	}

	/** Explain flags, preserve typed inputs, and exclude UI configuration and value inventories. */
	public function test_compact_field_metadata_and_guidance() {
		$result = $this->discover();
		$this->assertSame( 0, $this->value_lookups );
		$this->assertSame( 'Inspect fixture metadata.', $result['collection']['description'] );
		$fields = $result['fields'];
		$this->assertTrue( $fields['id']['readonly'] );
		$this->assertTrue( $fields['name']['required_on_create'] );
		$this->assertFalse( $fields['internal']['required_on_create'] );
		$this->assertSame( 120, $fields['name']['maxLength'] );
		$this->assertTrue( $fields['tokens']['is_tokens'] );
		$this->assertTrue( $fields['tokens']['multiple'] );
		$this->assertTrue( $fields['tokens']['has_options'] );
		$this->assertFalse( $fields['name']['has_options'] );
		$this->assertTrue( $fields['date']['is_date'] );
		$this->assertFalse( $fields['date']['is_date_time'] );
		$this->assertTrue( $fields['datetime']['is_date'] );
		$this->assertTrue( $fields['datetime']['is_date_time'] );
		$this->assertTrue( $fields['datetime']['nullable'] );
		$this->assertTrue( $fields['computed']['is_dynamic'] );
		$this->assertFalse( $fields['computed']['aggregatable'] );
		$this->assertSame( array(), $fields['computed']['query_filters'] );
		$this->assertSame( array( 'edit' ), $fields['computed']['context'] );
		$this->assertContains( 'datetime_after', $fields['datetime']['query_filters'] );
		$this->assertStringContainsString( 'new values are accepted', $result['important_info']['is_tokens'] );
		$this->assertStringContainsString( 'date and a time', $result['important_info']['is_date_time'] );
		$this->assertArrayNotHasKey( 'enum', $fields['choice'] );
		$this->assertArrayNotHasKey( 'suggestions', $fields['tokens'] );
		foreach ( array( 'js_props', 'admin_only_setting', 'validate_callback', 'sanitize_callback', 'fills', 'routes' ) as $excluded ) {
			$this->assertStringNotContainsString( '"' . $excluded . '"', wp_json_encode( $result ) );
		}
		$this->assertArrayHasKey( 'groupby', $result['aggregate_schema']['properties'] );
		$this->assertArrayHasKey( 'extra_fields', $result['aggregate_schema']['properties'] );
		$this->assertArrayHasKey( 'anyOf', $result['query_schema']['properties']['name'] );
		$this->assertArrayHasKey( 'anyOf', wp_get_ability( 'noptin/list-schema-fixture-records' )->get_input_schema()['properties']['name'] );
	}

	/** Option lookups retain exact configured values while token suggestions remain open-ended. */
	public function test_lazy_option_lookups() {
		$result = $this->discover();
		foreach ( array( 'choice', 'tokens' ) as $field ) {
			$lookup = $result['fields'][ $field ]['options_lookup'];
			$this->assertSame( 'noptin/get-schema-fixture-record-field-options', $lookup['ability'] );
			$this->assertSame( array( 'field' => $field ), $lookup['input'] );
			$options = wp_get_ability( $lookup['ability'] )->execute( $lookup['input'] );
			$this->assertNotWPError( $options );
			if ( 'choice' === $field ) {
				$this->assertSame( array( array( 'value' => 'Stored value with spaces', 'label' => 'Display label' ) ), $options['options'] );
			}
		}
		$this->assertSame( 2, $this->value_lookups );
	}

	/** Registered join dependencies point to related schema tools; disabled operations stay omitted. */
	public function test_join_discovery_and_operation_controls() {
		$result = $this->discover();
		$this->assertSame( 'noptin/get-schema-fixture-item-collection-schema', $result['joins']['items']['schema_ability'] );
		$this->assertSame( array( 'items' ), $result['joins']['other_items']['requires'] );
		$this->assertSame( 'items.', $result['joins']['items']['field_prefix'] );
		$this->assertSame( 'items__', $result['joins']['items']['expression_prefix'] );
		$this->assertStringContainsString( 'noptin/get-schema-fixture-item-collection-schema', $result['query_schema']['properties']['join']['description'] );
		add_filter( 'noptin_read_abilities', static function ( $operations, $collection ) {
			if ( 0 === strpos( $collection->get_name(), 'schema_fixture_' ) ) {
				return array_diff( $operations, array( 'aggregate', 'field-options' ) );
			}
			return $operations;
		}, 10, 2 );
		$result = $this->discover();
		$this->assertArrayNotHasKey( 'aggregate_schema', $result );
		$this->assertArrayNotHasKey( 'aggregate', $result['tools'] );
		$this->assertArrayNotHasKey( 'options_lookup', $result['fields']['choice'] );
		$this->assertSame( 0, $this->value_lookups );
	}

	/** The real subscriber schema is discoverable through the WordPress ability REST endpoint. */
	public function test_subscriber_metadata_through_rest() {
		rest_get_server();
		if ( ! did_action( 'rest_api_init' ) ) {
			do_action( 'rest_api_init' );
		}
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/noptin/get-subscriber-collection-schema/run' );
		$request->set_param( 'input', array() );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertTrue( $data['fields']['tags']['is_tokens'] );
		$this->assertStringStartsWith( 'Built-in subscriber segment.', $data['fields']['tags']['description'] );
		$this->assertSame( 'noptin/get-subscriber-field-options', $data['fields']['tags']['options_lookup']['ability'] );
		$this->assertStringContainsString( 'noptin/get-subscriber-collection-schema', wp_get_ability( 'noptin/list-subscribers' )->get_description() );
		wp_set_current_user( 0 );
		$this->assertContains( rest_do_request( $request )->get_status(), array( 401, 403 ) );
	}

	/** Metadata requires the collection's read capability and supports a final enrichment filter. */
	public function test_permissions_and_filter() {
		$this->assertTrue( $this->ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $this->ability->get_meta()['mcp']['public'] );
		$this->assertTrue( $this->ability->get_meta()['annotations']['readonly'] );
		wp_set_current_user( 0 );
		$this->assertFalse( $this->ability->check_permissions( array() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $this->ability->check_permissions( array() ) );
		wp_get_current_user()->add_cap( 'manage_options' );
		$this->assertTrue( $this->ability->check_permissions( array() ) );
		add_filter( 'hizzle_store_collection_abilities_schema', function ( $response, $collection ) {
			$this->assertSame( $this->collection, $collection );
			$response['important_info']['fixture'] = 'Extra collection guidance.';
			return $response;
		}, 10, 2 );
		$this->assertSame( 'Extra collection guidance.', $this->discover()['important_info']['fixture'] );
		$this->assertSame( 0, $this->value_lookups );
	}
}
