<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Collection-level ability descriptions retain each tool's purpose and discovery hints. */
class Test_Collection_Abilities_Description extends Noptin_Regression_Test_Case {

	/** Specific operation descriptions fall back to write and then the contextual default. */
	public function test_operation_fallbacks() {
		$collection = new Hizzle\Store\Collection( 'collection_description_fixture', array( 'name' => 'records', 'description' => 'Collection description.', 'labels' => array( 'abilities_read_operation_description' => 'Read records.', 'abilities_list_operation_description' => 'List records.', 'abilities_aggregate_operation_description' => 'Aggregate records.', 'abilities_write_operation_description' => 'Write records.', 'abilities_create_operation_description' => 'Create records.', 'abilities_delete_operation_description' => 'Delete records.' ) ) );
		foreach ( array( 'list' => 'List records.', 'aggregate' => 'Aggregate records.', 'tab' => 'Read records.', 'field-options' => 'Read records.', 'read' => 'Read records.', 'create' => 'Create records.', 'update' => 'Write records.', 'write' => 'Write records.', 'delete' => 'Delete records.' ) as $operation => $expected ) {
			$this->assertSame( $expected, $collection->get_abilities_description( $operation, 'Tool default.' ) );
		}
		$collection->labels['abilities_list_operation_description'] = null;
		$collection->labels['abilities_aggregate_operation_description'] = null;
		$this->assertSame( 'Read records.', $collection->get_abilities_description( 'list' ) );
		$this->assertSame( 'Read records.', $collection->get_abilities_description( 'aggregate' ) );
		$collection->labels['abilities_list_operation_description'] = 'Only list.';
		$this->assertSame( 'Only list.', $collection->get_abilities_description( 'list' ) );
		$this->assertSame( 'Read records.', $collection->get_abilities_description( 'read' ) );
		$this->assertSame( 'Read records.', $collection->get_abilities_description( 'aggregate' ) );
		$collection->labels['abilities_update_operation_description'] = 'Update records.';
		$this->assertSame( 'Update records.', $collection->get_abilities_description( 'update' ) );
		$collection->labels['abilities_create_operation_description'] = '';
		$this->assertSame( '', $collection->get_abilities_description( 'create' ) );
		foreach ( array( 'read', 'create', 'update', 'write', 'delete' ) as $operation ) {
			$collection->labels[ 'abilities_' . $operation . '_operation_description' ] = null;
		}
		foreach ( array( 'read', 'create', 'update', 'write', 'delete' ) as $operation ) {
			$this->assertSame( 'Collection description.', $collection->get_abilities_description( $operation ) );
			$this->assertSame( 'Tool default.', $collection->get_abilities_description( $operation, 'Tool default.' ) );
		}
	}

	/** The last filter receives operation and collection, runs dynamically, and leaves REST alone. */
	public function test_filter_and_discovery_scope() {
		$collection = new Hizzle\Store\Collection( 'collection_description_fixture', array( 'name' => 'filter_records', 'description' => 'Normal.' ) );
		$schema = $collection->get_rest_schema();
		$calls = array();
		$filter = static function ( $description, $operation, $actual ) use ( $collection, &$calls ) {
			if ( $actual !== $collection ) return $description;
			$calls[] = array( $description, $operation, $actual );
			return 'Final ' . $operation . '.';
		};
		add_filter( 'hizzle_store_collection_abilities_description', $filter, 20, 3 );
		foreach ( array( 'read', 'create', 'update', 'write', 'delete' ) as $operation ) {
			$this->assertSame( 'Final ' . $operation . '.', $collection->get_abilities_description( $operation, 'Default ' . $operation . '.' ) );
		}
		$this->assertCount( 5, $calls );
		$this->assertSame( array( 'Default read.', 'read', $collection ), $calls[0] );
		$collection->labels['abilities_read_operation_description'] = 'Changed read.';
		$collection->get_abilities_description();
		$this->assertSame( 'Changed read.', $calls[5][0] );
		$this->assertSame( $schema, $collection->get_rest_schema() );
		remove_filter( 'hizzle_store_collection_abilities_description', $filter, 20 );
		$this->assertSame( 'Changed read.', $collection->get_abilities_description() );
		$subscribers = noptin()->db()->store->get( 'subscribers' );
		$description = $subscribers->get_abilities_description( 'read', 'List subscribers.' );
		$this->assertStringStartsWith( 'List subscribers.', $description );
		$this->assertStringContainsString( 'discover available subscriber segments', $description );
		$this->assertSame( 1, substr_count( $description, 'noptin/list-subscribers' ) );
		foreach ( array( 'create', 'update', 'write' ) as $operation ) {
			$this->assertSame( 'Default.', $subscribers->get_abilities_description( $operation, 'Default.' ) );
		}
		$this->assertStringContainsString( 'email logs and tasks', $subscribers->get_abilities_description( 'delete', 'Default.' ) );
		$disable_list = static function ( $operations ) { return array_diff( $operations, array( 'list' ) ); };
		add_filter( 'noptin_read_abilities', $disable_list );
		$this->assertSame( 'Default.', $subscribers->get_abilities_description( 'read', 'Default.' ) );
	}

	/** Registered read tools advertise segment discovery without losing their operation text. */
	public function test_registered_read_descriptions() {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The WordPress Abilities API is required.' );
		}
		foreach ( array( 'list-subscribers' => 'List ', 'get-subscriber' => 'Retrieve one ', 'aggregate-subscribers' => 'Calculate counts ', 'get-subscriber-field-options' => 'Look up choices ', 'get-subscriber-tab' => 'Read a registered ' ) as $slug => $purpose ) {
			$description = wp_get_ability( 'noptin/' . $slug )->get_description();
			$this->assertStringStartsWith( $purpose, $description );
			$this->assertStringContainsString( 'discover available subscriber segments', $description );
			$this->assertStringContainsString( 'input schema of noptin/list-subscribers', $description );
			$this->assertStringContainsString( 'stored values and display labels', $description );
		}
		foreach ( array( 'create-subscriber', 'update-subscriber', 'delete-subscriber', 'bulk-update-subscribers', 'bulk-delete-subscribers', 'run-subscriber-action' ) as $slug ) {
			$this->assertStringNotContainsString( 'discover available subscriber segments', wp_get_ability( 'noptin/' . $slug )->get_description() );
		}
	}
	/** General and operation-specific metadata is declarative and the final filter remains authoritative. */
	public function test_declarative_important_info() {
		$collection = new Hizzle\Store\Collection( 'info_fixture', array(
			'name' => 'records',
			'abilities_important_info' => array(
				'general' => array( 'shared' => 'Common guidance.', 'override' => 'General value.' ),
				'write' => array( 'writes' => 'Shared write guidance.' ),
				'create' => array( 'override' => 'Creation value.' ),
				'update' => array( 'updates' => 'Preserve omitted fields.' ),
			),
		) );
		$this->assertSame( 'Creation value.', $collection->get_abilities_important_info( 'create' )['override'] );
		$this->assertSame( 'General value.', $collection->get_abilities_important_info( 'update' )['override'] );
		$this->assertArrayNotHasKey( 'writes', $collection->get_abilities_important_info( 'read' ) );
		$this->assertArrayNotHasKey( 'shared', $collection->get_abilities_important_info( 'update', false ) );
		$this->assertStringContainsString( 'Shared write guidance.', $collection->get_abilities_description( 'create', 'Create.' ) );
		$this->assertStringNotContainsString( 'General value.', $collection->get_abilities_description( 'create', 'Create.' ) );
		$filter = static function ( $description, $operation, $actual ) use ( $collection ) { return $actual === $collection ? 'Final replacement.' : $description; };
		add_filter( 'hizzle_store_collection_abilities_description', $filter, 20, 3 );
		$this->assertSame( 'Final replacement.', $collection->get_abilities_description( 'create' ) );
	}
}
