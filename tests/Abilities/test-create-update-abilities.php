<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Uses the real routes and persistence with a disposable collection. */
class Write_Ability_Fixture_Controller extends Hizzle\Store\REST_Controller {
	/** @var Hizzle\Store\Collection Fixture collection. */
	private $fixture;
	/** Bind the fixture. @param Hizzle\Store\Collection $collection Collection. */
	public function __construct( $collection ) {
		$this->fixture = $collection;
		parent::__construct( 'noptin', $collection->get_name() );
	}
	/** Retrieve the fixture. @return Hizzle\Store\Collection */
	public function fetch_collection() { return $this->fixture; }
}

/** Record invariants must hold through every REST write entry point. */
class Write_Ability_Fixture_Record extends Hizzle\Store\Record {
	/** @var int Save attempts. */
	public static $saves = 0;
	/** @var string Optional rejection mode. */
	public static $rejection = '';

	/** Supply internal values or reject a write at the persistence boundary. @return int|WP_Error */
	public function save() {
		++self::$saves;
		if ( 'error' === self::$rejection ) return new WP_Error( 'fixture_rejected', 'Rejected before saving.', array( 'status' => 403 ) );
		if ( 'throw' === self::$rejection ) throw new Hizzle\Store\Store_Exception( 'fixture_thrown', 'Rejected by exception.', 409 );
		if ( ! $this->get_id() ) $this->set( 'internal', 'generated' );
		return parent::save();
	}
}

/** Core write abilities preserve REST validation, unique selectors, and field restrictions. */
class Test_Datastore_Write_Abilities extends Noptin_Regression_Test_Case {
	/** @var Hizzle\Store\Collection Fixture schema. */
	private $collection;
	/** @var string Temporary table name. */
	private $table;
	/** @var WP_REST_Server Original server. */
	private $server;

	/** Register real routes and abilities around a temporary SQL table. */
	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) $this->markTestSkipped( 'Abilities API required.' );
		Write_Ability_Fixture_Record::$saves = 0;
		Write_Ability_Fixture_Record::$rejection = '';
		wp_get_ability( 'noptin/get-subscriber' );
		$this->server = $GLOBALS['wp_rest_server'] ?? null;
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// Fixture capabilities avoid WordPress's network-only user-management restrictions.
		wp_get_current_user()->add_cap( 'create_write_fixture_records' );
		wp_get_current_user()->add_cap( 'edit_write_fixture_records' );
		$this->collection = new Hizzle\Store\Collection( 'noptin', array(
			'name' => 'write_fixture_records', 'singular_name' => 'write_fixture_record',
			'object' => Write_Ability_Fixture_Record::class,
			'hidden' => array( 'id', 'internal' ), 'ignore' => array( 'ignored' ),
			'capabilities' => array( 'read' => 'read', 'create' => 'create_write_fixture_records', 'edit' => 'edit_write_fixture_records' ),
			'keys' => array( 'primary' => array( 'id' ), 'unique' => array( 'slug', 'external_id', 'email' ) ),
			'props' => array(
				'id' => array( 'type' => 'BIGINT', 'extra' => 'AUTO_INCREMENT' ),
				'name' => array( 'type' => 'VARCHAR', 'length' => 120, 'nullable' => false, 'create_abilities_description' => 'Required public name.' ),
				'slug' => array( 'type' => 'VARCHAR', 'length' => 160, 'nullable' => false ),
				'email' => array( 'type' => 'VARCHAR', 'length' => 160 ),
				'external_id' => array( 'type' => 'BIGINT' ),
				'internal' => array( 'type' => 'VARCHAR', 'nullable' => false ),
				'ignored' => array( 'type' => 'TEXT' ),
				'read_only' => array( 'type' => 'VARCHAR', 'readonly' => true ),
				'computed' => array( 'type' => 'TEXT', 'is_dynamic' => true ),
				'metadata' => array( 'type' => 'TEXT' ),
			),
		) );
		global $wpdb;
		$this->table = $this->collection->get_db_table_name();
		$this->assertNotFalse( $wpdb->query( "CREATE TEMPORARY TABLE `$this->table` (id BIGINT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, slug VARCHAR(160) UNIQUE NOT NULL, email VARCHAR(160) UNIQUE, external_id BIGINT UNIQUE, internal VARCHAR(160) NOT NULL, ignored TEXT, read_only VARCHAR(160), metadata LONGTEXT)" ) );
		$controller = new Write_Ability_Fixture_Controller( $this->collection );
		$controller->register_routes();
		$reflection = new ReflectionClass( Hizzle\Store\Abilities::class );
		$builder = $reflection->newInstanceWithoutConstructor();
		$property = $reflection->getProperty( 'controller' );
		$property->setAccessible( true );
		$property->setValue( $builder, $controller );
		$hook = $GLOBALS['wp_filter']['wp_abilities_api_init'];
		$GLOBALS['wp_filter']['wp_abilities_api_init'] = new WP_Hook();
		add_action( 'wp_abilities_api_init', array( $builder, 'register' ) );
		try { do_action( 'wp_abilities_api_init' ); } finally { $GLOBALS['wp_filter']['wp_abilities_api_init'] = $hook; }
	}

	/** Remove fixture tools, routes, and data. */
	public function tear_down() {
		if ( $this->table ) {
			global $wpdb;
			$wpdb->query( "DROP TEMPORARY TABLE `$this->table`" );
			foreach ( array( 'list-write-fixture-records', 'get-write-fixture-record', 'create-write-fixture-record', 'update-write-fixture-record', 'delete-write-fixture-record', 'aggregate-write-fixture-records', 'get-write-fixture-record-collection-schema' ) as $slug ) {
				if ( wp_has_ability( 'noptin/' . $slug ) ) wp_unregister_ability( 'noptin/' . $slug );
			}
			$GLOBALS['wp_rest_server'] = $this->server;
		}
		parent::tear_down();
	}

	/** Run a fixture ability. @return array|WP_Error */
	private function execute( $operation, $args ) {
		return wp_get_ability( 'noptin/' . $operation . '-write-fixture-record' )->execute( $args );
	}

	/** Invoke the registered callback directly to verify its own field restrictions. */
	private function direct_execute( $operation, $input ) {
		$ability = wp_get_ability( 'noptin/' . $operation . '-write-fixture-record' );
		$property = new ReflectionProperty( WP_Ability::class, 'execute_callback' );
		$property->setAccessible( true );
		return call_user_func( $property->getValue( $ability ), $input );
	}
	/** Required inputs and forbidden fields come from the collection/REST schema. */
	public function test_schema_and_required_rest_validation() {
		$create = wp_get_ability( 'noptin/create-write-fixture-record' );
		$schema = $create->get_input_schema();
		$this->assertSame( array( 'name', 'slug' ), $schema['required'] );
		$this->assertSame( 'Required public name.', $schema['properties']['name']['description'] );
		foreach ( array( 'internal', 'ignored', 'read_only', 'computed', 'metadata', 'id' ) as $field ) {
			$this->assertArrayNotHasKey( $field, $schema['properties'] );
			$this->assertWPError( $create->validate_input( array( 'name' => 'Name', 'slug' => 'key', $field => 'forbidden' ) ) );
			$this->assertWPError( $this->direct_execute( 'create', array( 'name' => 'Name', 'slug' => 'key', $field => 'forbidden' ) ) );
		}
		$result = $this->direct_execute( 'create', array( 'slug' => 'missing-name' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'rest_missing_callback_param', $result->get_error_code() );
		$this->assertSame( 0, Write_Ability_Fixture_Record::$saves );
	}

	/** Unique selectors stay separate from edited keys, with special characters encoded once. */
	public function test_create_and_unique_key_updates() {
		$record = $this->execute( 'create', array( 'name' => 'Original', 'slug' => 'spaces/+%2F', 'email' => 'original+person@example.test', 'external_id' => 41 ) );
		$this->assertNotWPError( $record );
		$this->assertSame( 'generated', $record['internal'] );
		foreach ( array( 'id' => $record['id'], 'slug' => $record['slug'], 'external_id' => 41, 'email' => $record['email'] ) as $key => $value ) {
			$updated = $this->execute( 'update', array( $key => $value, 'fields' => array( 'name' => 'By ' . $key ) ) );
			$this->assertNotWPError( $updated );
			$this->assertSame( $record['id'], $updated['id'] );
			$this->assertSame( 'By ' . $key, $updated['name'] );
			$this->assertSame( $record['slug'], $updated['slug'] );
		}
		$updated = $this->execute( 'update', array( 'email' => $record['email'], 'fields' => array( 'email' => 'changed+person@example.test' ) ) );
		$this->assertNotWPError( $updated );
		$this->assertSame( 'changed+person@example.test', $updated['email'] );
		$this->assertWPError( $this->execute( 'update', array( 'slug' => 'missing', 'fields' => array( 'name' => 'Absent' ) ) ) );
	}

	/** Empty/ambiguous updates and create/edit permission failures never save records. */
	public function test_permissions_and_update_shape() {
		$update = wp_get_ability( 'noptin/update-write-fixture-record' );
		foreach ( array( array( 'fields' => array( 'name' => 'No ID' ) ), array( 'id' => 1, 'slug' => 'ambiguous', 'fields' => array( 'name' => 'Name' ) ), array( 'id' => 1, 'fields' => array() ), array( 'id' => 1, 'fields' => array( 'internal' => 'forbidden' ) ) ) as $input ) {
			$this->assertWPError( $this->direct_execute( 'update', $input ) );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( wp_get_ability( 'noptin/create-write-fixture-record' )->check_permissions( array( 'name' => 'Name', 'slug' => 'key' ) ) );
		$this->assertFalse( $update->check_permissions( array( 'id' => 1, 'fields' => array( 'name' => 'Name' ) ) ) );
		$this->assertSame( 0, Write_Ability_Fixture_Record::$saves );
	}

	/** Record save errors are honored by ordinary, import, and bulk-update handlers. */
	public function test_record_save_rejection_paths() {
		foreach ( array( 'error', 'throw' ) as $mode ) {
			Write_Ability_Fixture_Record::$rejection = $mode;
			$result = $this->execute( 'create', array( 'name' => 'Rejected', 'slug' => $mode ) );
			$this->assertWPError( $result );
			$this->assertSame( 'error' === $mode ? 'fixture_rejected' : 'fixture_thrown', $result->get_error_code() );
		}
		Write_Ability_Fixture_Record::$rejection = '';
		$record = $this->execute( 'create', array( 'name' => 'Original', 'slug' => 'kept' ) );
		$this->assertNotWPError( $record );
		Write_Ability_Fixture_Record::$rejection = 'error';
		$request = new WP_REST_Request( 'PATCH', '/noptin/v1/write_fixture_records' );
		$request->set_body_params( array( 'include' => array( $record['id'] ), 'bulk_update' => array( 'name' => 'Rejected' ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 'fixture_rejected', $response->get_data()[ $record['id'] ]['error'] );
		$request = new WP_REST_Request( 'POST', '/noptin/v1/write_fixture_records/batch' );
		$request->set_body_params( array( 'import' => array( array( 'name' => 'Imported', 'slug' => 'import-rejected' ) ) ) );
		$response = rest_do_request( $request );
		$this->assertTrue( $response->get_data()['import'][0]['is_error'] );
	}
}
