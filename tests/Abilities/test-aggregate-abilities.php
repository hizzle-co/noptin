<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Dashboard-shaped reports run through ability validation, permissions, REST, and SQL. */
class Test_Datastore_Aggregate_Abilities extends Noptin_Regression_Test_Case {
	/** @var array Temporary fixture table names. */
	private $tables = array();
	/** @var WP_Ability Registered fixture aggregate ability. */
	private $ability;
	/** @var Hizzle\Store\Collection Fixture payment collection. */
	private $collection;

	/** Create isolated reporting tables in the disposable PHPUnit database. */
	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The WordPress Abilities API is required.' );
		}
		wp_get_ability( 'noptin/aggregate-subscribers' );
		rest_get_server();
		if ( ! did_action( 'rest_api_init' ) ) {
			do_action( 'rest_api_init' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$schemas = array(
			'report_customers' => array( 'singular_name' => 'report_customer', 'props' => array( 'id' => array( 'type' => 'BIGINT' ), 'country' => array( 'type' => 'VARCHAR' ), 'city' => array( 'type' => 'VARCHAR' ), 'state' => array( 'type' => 'VARCHAR' ), 'score' => array( 'type' => 'INT' ) ) ),
			'report_products' => array( 'singular_name' => 'report_product', 'props' => array( 'id' => array( 'type' => 'BIGINT' ), 'name' => array( 'type' => 'VARCHAR' ) ) ),
			'report_plans' => array( 'singular_name' => 'report_plan', 'props' => array( 'id' => array( 'type' => 'BIGINT' ), 'name' => array( 'type' => 'VARCHAR' ), 'product_id' => array( 'type' => 'BIGINT' ) ) ),
			'report_payments' => array(
				'singular_name' => 'report_payment',
				'labels' => array( 'abilities_list_operation_description' => 'List fixture records.', 'abilities_read_operation_description' => 'Read one fixture record.', 'abilities_aggregate_operation_description' => 'Summarize fixture records.' ),
				'joins' => array(
					'customers' => array( 'collection' => 'noptin_report_customers', 'on' => 'customer_id', 'type' => 'LEFT' ),
					'plans' => array( 'collection' => 'noptin_report_plans', 'on' => 'plan_id', 'type' => 'LEFT' ),
					'products' => array( 'collection' => 'noptin_report_products', 'on' => 'plans.product_id', 'type' => 'LEFT' ),
				),
				'props' => array(
					'id' => array( 'type' => 'BIGINT' ), 'customer_id' => array( 'type' => 'BIGINT' ), 'plan_id' => array( 'type' => 'BIGINT' ),
					'amount' => array( 'type' => 'DECIMAL' ), 'currency_rate' => array( 'type' => 'DECIMAL' ),
					'discount' => array( 'type' => 'DECIMAL' ), 'subtotal' => array( 'type' => 'DECIMAL' ), 'amount_refunded' => array( 'type' => 'DECIMAL' ),
					'status' => array( 'type' => 'VARCHAR' ), 'type' => array( 'type' => 'VARCHAR' ), 'date_completed' => array( 'type' => 'DATETIME' ),
					'first_name' => array( 'type' => 'VARCHAR' ), 'last_name' => array( 'type' => 'VARCHAR' ), 'email' => array( 'type' => 'VARCHAR' ),
				),
			),
		);
		$store = Hizzle\Store\Store::init( 'noptin', $schemas );
		global $wpdb;
		foreach ( $schemas as $name => $schema ) {
			$collection = $store->get( $name );
			$table = $collection->get_db_table_name();
			$columns = array();
			foreach ( $schema['props'] as $field => $prop ) {
				$type = $prop['type'];
				if ( 'VARCHAR' === $type ) $type = 'VARCHAR(100)';
				if ( 'DECIMAL' === $type ) $type = 'DECIMAL(12,4)';
				$columns[] = "`$field` $type";
			}
			$this->assertNotFalse( $wpdb->query( "CREATE TEMPORARY TABLE `$table` (" . implode( ',', $columns ) . ')' ) );
			$this->tables[] = $table;
			$controllers[ $name ] = new Hizzle\Store\REST_Controller( 'noptin', $name );
			$controllers[ $name ]->register_routes();
		}
		$this->collection = $store->get( 'report_payments' );
		foreach ( array( array( 1, 'Kenya', 'Nairobi', 'Nairobi', 2 ), array( 2, 'France', 'Paris', 'Paris', 3 ) ) as $row ) {
			$wpdb->insert( $store->get( 'report_customers' )->get_db_table_name(), array_combine( array( 'id', 'country', 'city', 'state', 'score' ), $row ) );
		}
		foreach ( array( array( 1, 'Alpha' ), array( 2, 'Beta' ) ) as $row ) {
			$wpdb->insert( $store->get( 'report_products' )->get_db_table_name(), array_combine( array( 'id', 'name' ), $row ) );
			$wpdb->insert( $store->get( 'report_plans' )->get_db_table_name(), array( 'id' => $row[0], 'name' => $row[1] . ' plan', 'product_id' => $row[0] ) );
		}
		foreach ( array( array( 1, 1, 10, 2, 'completed', 'payment', '2026-11-02 12:00:00' ), array( 2, 2, 30, 1, 'refunded', 'renewal', '2026-11-03 12:00:00' ), array( 3, 1, 20, 2, 'completed', 'payment', '2026-11-09 12:00:00' ) ) as $row ) {
			$data = array_combine( array( 'id', 'customer_id', 'amount', 'currency_rate', 'status', 'type', 'date_completed' ), $row );
			$data += array( 'plan_id' => $row[1], 'first_name' => 'Person', 'last_name' => (string) $row[1], 'email' => 'person' . $row[1] . '@example.test', 'discount' => 0, 'subtotal' => $row[2], 'amount_refunded' => 0 );
			$this->assertNotFalse( $wpdb->insert( $this->collection->get_db_table_name(), $data ) );
		}
		// Register only the fixture builder on the required hook, preserving all real callbacks.
		$reflection = new ReflectionClass( Hizzle\Store\Abilities::class );
		$builder = $reflection->newInstanceWithoutConstructor();
		$property = $reflection->getProperty( 'controller' );
		$property->setAccessible( true );
		$property->setValue( $builder, $controllers['report_payments'] );
		$original = $GLOBALS['wp_filter']['wp_abilities_api_init'];
		$GLOBALS['wp_filter']['wp_abilities_api_init'] = new WP_Hook();
		add_action( 'wp_abilities_api_init', array( $builder, 'register' ) );
		try {
			do_action( 'wp_abilities_api_init' );
		} finally {
			$GLOBALS['wp_filter']['wp_abilities_api_init'] = $original;
		}
		$this->ability = wp_get_ability( 'noptin/aggregate-report-payments' );
		$this->assertNotNull( $this->ability );
	}

	/** Remove temporary tables and fixture abilities without touching site data. */
	public function tear_down() {
		global $wpdb;
		foreach ( $this->tables as $table ) {
			$wpdb->query( "DROP TEMPORARY TABLE `$table`" );
		}
		if ( function_exists( 'wp_unregister_ability' ) ) {
			foreach ( array( 'list-report-payments', 'get-report-payment', 'aggregate-report-payments', 'get-report-payment-field-options', 'get-report-payment-collection-schema', 'delete-report-payment', 'create-report-payment', 'update-report-payment' ) as $slug ) {
				if ( wp_has_ability( 'noptin/' . $slug ) ) wp_unregister_ability( 'noptin/' . $slug );
			}
		}
		parent::tear_down();
	}

	/** Execute a fixture report through the public ability callback. @param array $input Query input. @return array */
	private function report( $input ) {
		$result = $this->ability->execute( $input + array( 'status' => array( 'completed', 'refunded', 'partially-refunded' ), 'type' => array( 'payment', 'renewal' ), 'date_completed_after' => '2026-11-01 00:00:00', 'date_completed_before' => '2026-11-30 23:59:59' ) );
		$this->assertNotWPError( $result );
		return $result['results'];
	}

	/** Revenue summaries support normalized math, multiple functions, dates, and array filters. */
	public function test_revenue_and_dates() {
		$metric = array( array( 'function' => 'SUM', 'expression' => 'amount * currency_rate' ), array( 'function' => 'AVG', 'expression' => 'amount * currency_rate', 'as' => 'average' ) );
		$rows = $this->report( array( 'aggregate' => array( 'amount' => $metric, 'id' => 'COUNT', 'subtotal' => array( 'SUM', 'AVG' ) ), 'groupby' => array( 'date_completed' => 'month' ) ) );
		$this->assertCount( 1, $rows );
		$this->assertEquals( 90, $rows[0]->sum_amount );
		$this->assertEquals( 30, $rows[0]->average );
		$this->assertEquals( 3, $rows[0]->count_id );
		$this->assertSame( '2026-11-01', $rows[0]->cast_date_completed );
		$this->assertEquals( 20, $rows[0]->avg_subtotal );
		$rows = $this->report( array( 'aggregate' => array( 'id' => 'COUNT' ), 'groupby' => array( 'date_completed' => 'day_of_week' ), 'orderby' => 'count_id', 'order' => 'desc', 'number' => 1 ) );
		$this->assertCount( 1, $rows );
		$this->assertEquals( 2, $rows[0]->count_id );
		$this->assertEquals( 0, $rows[0]->cast_date_completed );
	}

	/** Joined geography, dependent catalog joins, extra customer fields, and distinct work. */
	public function test_joined_reports() {
		$aggregate = array( 'amount' => array( array( 'function' => 'SUM', 'expression' => 'amount * currency_rate' ) ), 'id' => 'COUNT' );
		foreach ( array( 'country', 'city', 'state' ) as $field ) {
			$rows = $this->report( array( 'aggregate' => $aggregate, 'join' => array( 'customers' ), 'groupby' => array( 'customers.' . $field => 'name' ), 'orderby' => 'sum_amount', 'order' => 'desc', 'number' => 30 ) );
			$this->assertCount( 2, $rows );
			$this->assertEquals( 60, $rows[0]->sum_amount );
		}
		foreach ( array( 'plans', 'products' ) as $alias ) {
			$rows = $this->report( array( 'aggregate' => $aggregate, 'join' => array( 'plans', 'products' ), 'groupby' => array( $alias . '.name' => 'name' ), 'orderby' => 'sum_amount', 'order' => 'desc' ) );
			$this->assertCount( 2, $rows );
			$this->assertEquals( 60, $rows[0]->sum_amount );
		}
		$rows = $this->report( array( 'aggregate' => $aggregate, 'groupby' => array( 'customer_id' ), 'extra_fields' => array( 'first_name', 'last_name', 'email' ), 'orderby' => 'sum_amount', 'order' => 'desc' ) );
		$this->assertSame( 'person1@example.test', $rows[0]->email );
		$rows = $this->report( array( 'aggregate' => array( 'customers.id' => array( array( 'function' => 'COUNT', 'distinct' => true ) ), 'amount' => array( array( 'function' => 'SUM', 'expression' => 'amount * customers__score' ) ) ), 'join' => 'customers, plans' ) );
		$this->assertEquals( 2, $rows[0]->count_customers_id );
		$this->assertEquals( 150, $rows[0]->sum_amount );
	}

	/** Discovery names related tools, dependencies, aliases, and preserves validation and permissions. */
	public function test_discovery_validation_and_permissions() {
		$schema = $this->ability->get_input_schema();
		$description = $schema['properties']['join']['description'];
		$this->assertStringContainsString( 'noptin/get-report-customer-collection-schema', $description );
		$this->assertStringContainsString( 'plans.product_id = products.id', $description );
		$this->assertStringContainsString( 'Include plans first.', $description );
		$this->assertStringContainsString( 'customers.', $description );
		$this->assertArrayHasKey( 'anyOf', $schema['properties']['status'] );
		$this->assertSame( 'List fixture records.', wp_get_ability( 'noptin/list-report-payments' )->get_description() );
		$this->assertSame( 'Read one fixture record.', wp_get_ability( 'noptin/get-report-payment' )->get_description() );
		$this->assertSame( 'Summarize fixture records.', $this->ability->get_description() );
		$this->assertLessThan( 25000, strlen( wp_json_encode( $schema ) ), 'Metric schemas must not expand once per column.' );
		foreach ( array(
			array( 'aggregate' => array( 'id' => 'DROP' ) ),
			array( 'aggregate' => array( 'id' => array( array( 'function' => 'COUNT', 'as' => 'bad;alias' ) ) ) ),
			array( 'aggregate' => array( 'id' => 'COUNT' ), 'join' => array( 'unknown' ) ),
			array( 'aggregate' => array( 'id' => 'COUNT' ), 'groupby' => array( 'unknown' => 'name' ) ),
			array( 'aggregate' => array( 'id' => 'COUNT' ), 'number' => 0 ),
		) as $input ) {
			$this->assertWPError( $this->ability->validate_input( $input ) );
		}
		$this->assertWPError( $this->ability->execute( array( 'aggregate' => array( 'unknown' => 'COUNT' ) ) ) );
		$this->assertWPError( $this->ability->execute( array( 'aggregate' => array( 'amount' => array( array( 'function' => 'SUM', 'expression' => 'unknown * amount' ) ) ) ) ) );
		wp_set_current_user( 0 );
		$this->assertFalse( $this->ability->check_permissions( array( 'aggregate' => array( 'id' => 'COUNT' ) ) ) );
	}
}
