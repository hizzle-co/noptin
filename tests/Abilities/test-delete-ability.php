<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Exercise the real REST lookup and granular delete permission without replacing Noptin's store. */
class Delete_Ability_Fixture_Controller extends Hizzle\Store\REST_Controller {
	/** @var Hizzle\Store\Collection Fixture collection. */
	private $fixture;
	/** @var int Record lookup calls, including permission checks. */
	public $lookups = 0;
	/** @var bool Simulate a failed delete callback. */
	public $fail_delete = false;

	/** Bind a fixture. @param Hizzle\Store\Collection $collection Fixture collection. */
	public function __construct( $collection ) {
		$this->fixture = $collection;
		parent::__construct( 'noptin', $collection->get_name() );
	}

	/** Return the fixture collection. @return Hizzle\Store\Collection */
	public function fetch_collection() {
		return $this->fixture;
	}

	/** Count actual lookups. @param WP_REST_Request|int $request Request. @return Hizzle\Store\Record|null */
	protected function get_object( $request ) {
		++$this->lookups;
		return parent::get_object( $request );
	}

	/** Propagate simulated storage failures through the same REST dispatch. @param WP_REST_Request $request Delete request. @return WP_REST_Response|WP_Error */
	public function delete_item( $request ) {
		if ( $this->fail_delete ) {
			return new WP_Error( 'fixture_delete_failed', 'The record could not be deleted.', array( 'status' => 500 ) );
		}
		return parent::delete_item( $request );
	}
}

/** Core deletion accepts unique selectors while retaining REST validation and deletion capabilities. */
class Test_Datastore_Delete_Ability extends Noptin_Regression_Test_Case {
	/** @var Hizzle\Store\Collection Fixture collection. */
	private $collection;
	/** @var Delete_Ability_Fixture_Controller Fixture controller. */
	private $controller;
	/** @var Hizzle\Store\Abilities Fixture ability registrar. */
	private $builder;
	/** @var WP_Ability Core delete ability. */
	private $ability;
	/** @var string Temporary fixture table. */
	private $table;
	/** @var array Fixture rows indexed by ID. */
	private $rows = array();
	/** @var WP_REST_Server|null Original REST server restored after the fixture. */
	private $original_rest_server;
	/** @var bool Whether this test replaced the REST server. */
	private $replaced_rest_server = false;

	/** Use temporary tables in the disposable PHPUnit database and real controller callbacks. */
	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The WordPress Abilities API is required.' );
		}
		wp_get_ability( 'noptin/get-subscriber' );
		// Each fixture needs fresh callbacks, including its failure and lookup spies.
		$this->original_rest_server = $GLOBALS['wp_rest_server'] ?? null;
		$this->replaced_rest_server = true;
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// A fixture capability can be granted to site users on both single-site and multisite.
		wp_get_current_user()->add_cap( 'delete_fixture_records' );
		$this->collection = new Hizzle\Store\Collection( 'noptin', array(
			'name' => 'delete_fixture_records', 'singular_name' => 'delete_fixture_record',
			'object' => Hizzle\Store\Record::class,
			'capabillity' => 'read',
			'capabilities' => array( 'read' => 'read', 'delete' => 'delete_fixture_records' ),
			'keys' => array( 'primary' => array( 'id' ), 'unique' => array( 'slug', 'external_id', 'email' ) ),
			'props' => array(
				'id' => array( 'type' => 'BIGINT' ),
				'slug' => array( 'type' => 'VARCHAR', 'length' => 160, 'description' => 'The public key.', 'delete_abilities_description' => 'Select the public key of the record to delete.' ),
				'external_id' => array( 'type' => 'BIGINT' ),
				'email' => array( 'type' => 'VARCHAR', 'length' => 160 ),
			),
		) );
		global $wpdb;
		$this->table = $this->collection->get_db_table_name();
		$this->assertNotFalse( $wpdb->query( "CREATE TEMPORARY TABLE `$this->table` (id BIGINT PRIMARY KEY, slug VARCHAR(160) UNIQUE, external_id BIGINT UNIQUE, email VARCHAR(160) UNIQUE)" ) );
		for ( $id = 1; $id <= 4; ++$id ) {
			$this->rows[ $id ] = array( 'id' => $id, 'slug' => 2 === $id ? 'key with spaces/+%2F' : 'key-' . $id, 'external_id' => 100 + $id, 'email' => 'fixture+' . $id . '@example.test' );
			$this->assertNotFalse( $wpdb->insert( $this->table, $this->rows[ $id ] ) );
		}
		$this->controller = new Delete_Ability_Fixture_Controller( $this->collection );
		$this->controller->register_routes();
		$reflection = new ReflectionClass( Hizzle\Store\Abilities::class );
		$this->builder = $reflection->newInstanceWithoutConstructor();
		$property = $reflection->getProperty( 'controller' );
		$property->setAccessible( true );
		$property->setValue( $this->builder, $this->controller );
		$this->register_fixture();
		$this->ability = wp_get_ability( 'noptin/delete-delete-fixture-record' );
		$this->assertNotNull( $this->ability );
	}

	/** Register only this fixture on the required abilities hook. */
	private function register_fixture() {
		$original = $GLOBALS['wp_filter']['wp_abilities_api_init'];
		$GLOBALS['wp_filter']['wp_abilities_api_init'] = new WP_Hook();
		add_action( 'wp_abilities_api_init', array( $this->builder, 'register' ) );
		try {
			do_action( 'wp_abilities_api_init' );
		} finally {
			$GLOBALS['wp_filter']['wp_abilities_api_init'] = $original;
		}
	}

	/** Remove fixture ability registrations before changing enabled operations or ending a test. */
	private function unregister_fixture() {
		foreach ( array( 'get-delete-fixture-record', 'delete-delete-fixture-record', 'create-delete-fixture-record', 'update-delete-fixture-record', 'list-delete-fixture-records', 'aggregate-delete-fixture-records', 'get-delete-fixture-record-collection-schema' ) as $slug ) {
			if ( wp_has_ability( 'noptin/' . $slug ) ) wp_unregister_ability( 'noptin/' . $slug );
		}
	}

	/** Drop temporary data and fixture tools. */
	public function tear_down() {
		global $wpdb;
		if ( $this->table ) $wpdb->query( "DROP TEMPORARY TABLE `$this->table`" );
		if ( function_exists( 'wp_has_ability' ) ) $this->unregister_fixture();
		if ( $this->replaced_rest_server ) $GLOBALS['wp_rest_server'] = $this->original_rest_server;
		parent::tear_down();
	}

	/** Get current fixture row count. @return int */
	private function row_count() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$this->table`" );
	}

	/** Each advertised unique key deletes exactly its target, including encoded characters. */
	public function test_each_unique_selector() {
		$get = wp_get_ability( 'noptin/get-delete-fixture-record' );
		$this->assertSame( array_keys( $get->get_input_schema()['properties'] ), array_keys( $this->ability->get_input_schema()['properties'] ) );
		$this->assertStringStartsWith( 'Select the public key', $this->ability->get_input_schema()['properties']['slug']['description'] );
		foreach ( array( 'id', 'slug', 'external_id', 'email' ) as $index => $key ) {
			$id = $index + 1;
			$input = array( $key => $this->rows[ $id ][ $key ] );
			$this->assertSame( $id, $get->execute( $input )['id'] );
			$this->assertSame( array( 'deleted' => true ), $this->ability->execute( $input ) );
			$this->assertSame( 4 - $id, $this->row_count() );
		}
	}

	/** Invalid or ambiguous selectors cannot reach lookup or deletion, including direct callbacks. */
	public function test_selector_validation() {
		foreach ( array( array(), array( 'id' => 0 ), array( 'id' => -1 ), array( 'slug' => '' ), array( 'email' => 'invalid' ), array( 'external_id' => array( 101 ) ), array( 'unknown' => 1 ) ) as $input ) {
			$this->assertWPError( $this->ability->validate_input( $input ) );
		}
		$input = array( 'id' => 1, 'slug' => $this->rows[2]['slug'] );
		$error = $this->ability->check_permissions( $input );
		$this->assertWPError( $error );
		$this->assertSame( 'hizzle_store_invalid_identifier', $error->get_error_code() );
		$execute = new ReflectionMethod( Hizzle\Store\Abilities::class, 'execute' );
		$execute->setAccessible( true );
		$this->assertWPError( $execute->invoke( $this->builder, 'delete', $this->controller->get_collection_route(), $this->collection, $input ) );
		$this->assertSame( 0, $this->controller->lookups );
		$this->assertSame( 4, $this->row_count() );
	}

	/** Read permission does not imply deletion permission, and denied requests do not look up records. */
	public function test_granular_delete_permission() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$get = wp_get_ability( 'noptin/get-delete-fixture-record' );
		$this->assertTrue( $get->check_permissions( array( 'id' => 1 ) ) );
		$this->controller->lookups = 0;
		$this->assertFalse( $this->ability->check_permissions( array( 'slug' => $this->rows[2]['slug'] ) ) );
		$this->assertFalse( $this->ability->check_permissions( array( 'slug' => 'missing' ) ) );
		$this->assertSame( 0, $this->controller->lookups );
		$this->assertSame( 4, $this->row_count() );
		wp_get_current_user()->add_cap( 'delete_fixture_records' );
		$this->assertTrue( $this->ability->check_permissions( array( 'external_id' => 103 ) ) );
		$this->assertSame( array( 'deleted' => true ), $this->ability->execute( array( 'external_id' => 103 ) ) );
		$this->assertSame( 3, $this->row_count() );
	}

	/** Missing records and failed REST deletions return errors, never a success object. */
	public function test_rest_errors_are_preserved() {
		$error = $this->ability->execute( array( 'slug' => 'missing' ) );
		$this->assertWPError( $error );
		$this->assertSame( 404, $error->get_error_data()['status'] );
		$this->controller->fail_delete = true;
		$error = $this->ability->execute( array( 'id' => 1 ) );
		$this->assertWPError( $error );
		$this->assertSame( 'fixture_delete_failed', $error->get_error_code() );
		$this->assertSame( 4, $this->row_count() );
	}

	/** The native ability REST channel retains the mutation method and unique selector contract. */
	public function test_native_rest_delete() {
		$request = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/noptin/delete-delete-fixture-record/run' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'input' => array( 'slug' => $this->rows[2]['slug'] ) ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'deleted' => true ), $response->get_data() );
		$this->assertSame( 3, $this->row_count() );
		wp_set_current_user( 0 );
		$request->set_body( wp_json_encode( array( 'input' => array( 'external_id' => 103 ) ) ) );
		$this->assertContains( rest_do_request( $request )->get_status(), array( 401, 403 ) );
		$this->assertSame( 3, $this->row_count() );
	}

	/** Writes can be disabled independently, and delete remains available without read tools. */
	public function test_write_operation_controls() {
		$disable_delete = static function ( $operations, $collection ) {
			return 'delete_fixture_records' === $collection->get_name() ? array() : $operations;
		};
		add_filter( 'noptin_write_abilities', $disable_delete, 10, 2 );
		$this->unregister_fixture();
		$this->register_fixture();
		$this->assertFalse( wp_has_ability( 'noptin/delete-delete-fixture-record' ) );
		$this->assertTrue( wp_has_ability( 'noptin/get-delete-fixture-record' ) );
		$schema = wp_get_ability( 'noptin/get-delete-fixture-record-collection-schema' )->execute( array() );
		$this->assertArrayNotHasKey( 'delete', $schema['tools'] );
		remove_filter( 'noptin_write_abilities', $disable_delete, 10 );
		add_filter( 'noptin_read_abilities', $disable_delete, 10, 2 );
		$this->unregister_fixture();
		$this->register_fixture();
		$this->assertFalse( wp_has_ability( 'noptin/get-delete-fixture-record' ) );
		$this->assertTrue( wp_has_ability( 'noptin/delete-delete-fixture-record' ) );
		$this->assertSame( array( 'deleted' => true ), wp_get_ability( 'noptin/delete-delete-fixture-record' )->execute( array( 'id' => 1 ) ) );
	}
}
