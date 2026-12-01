<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Datastore property ability descriptions and operation-sensitive filters. */
class Test_Prop_Abilities_Description extends Noptin_Regression_Test_Case {

	/** Specific descriptions win over write and normal descriptions without changing REST. */
	public function test_operation_fallbacks() {
		$prop = new Hizzle\Store\Prop( 'description_fixture_records', array( 'name' => 'choice', 'type' => 'VARCHAR', 'description' => 'Normal description.', 'read_abilities_description' => 'Read guidance.', 'write_abilities_description' => 'Write guidance.', 'create_abilities_description' => 'Create guidance.', 'delete_abilities_description' => 'Delete guidance.' ) );
		foreach ( array( 'read' => 'Read guidance.', 'create' => 'Create guidance.', 'update' => 'Write guidance.', 'write' => 'Write guidance.', 'delete' => 'Delete guidance.' ) as $operation => $expected ) {
			$this->assertSame( $expected, $prop->get_abilities_description( $operation ) );
		}
		$prop->update_abilities_description = 'Update guidance.';
		$this->assertSame( 'Update guidance.', $prop->get_abilities_description( 'update' ) );
		$prop->create_abilities_description = '';
		$this->assertSame( '', $prop->get_abilities_description( 'create' ) );
		$prop->read_abilities_description = null;
		$prop->write_abilities_description = null;
		$prop->create_abilities_description = null;
		$prop->update_abilities_description = null;
		$prop->delete_abilities_description = null;
		foreach ( array( 'read', 'create', 'update', 'write', 'delete' ) as $operation ) {
			$this->assertSame( 'Normal description.', $prop->get_abilities_description( $operation ) );
			$this->assertSame( 'Contextual filter.', $prop->get_abilities_description( $operation, 'Contextual filter.' ) );
		}
		$this->assertSame( 'Normal description.', $prop->get_rest_schema()['description'] );
	}

	/** The filter receives the operation and property and runs afresh on every call. */
	public function test_filter_and_central_lookup() {
		$collection = noptin()->db()->store->get( 'subscribers' );
		$prop = new Hizzle\Store\Prop( 'description_fixture_records', array( 'name' => 'choice', 'type' => 'VARCHAR', 'description' => 'Normal.', 'enum' => array( 'A value with spaces' => 'A label' ) ) );
		$calls = array();
		$filter = static function ( $description, $operation, $actual ) use ( &$calls, $prop ) {
			if ( $actual !== $prop ) return $description;
			$calls[] = array( $description, $operation, $actual );
			return $description . ' Filtered for ' . $operation . '.';
		};
		add_filter( 'hizzle_store_prop_abilities_description', $filter, 20, 3 );
		foreach ( array( 'read', 'create', 'update', 'write', 'delete' ) as $operation ) {
			$this->assertSame( 'Normal. Filtered for ' . $operation . '.', $prop->get_abilities_description( $operation ) );
		}
		$this->assertCount( 5, $calls );
		$this->assertSame( $prop, $calls[0][2] );
		$this->assertSame( 'Normal.', $calls[0][0] );
		$description = Hizzle\Store\Abilities::describe_field( $collection, $prop, 'Query context.', 'create' );
		$this->assertStringStartsWith( 'Query context.', $description );
		$this->assertStringEndsWith( 'Filtered for create.', $description );
		$this->assertStringContainsString( 'noptin/get-subscriber-field-options', $calls[5][0] );
		$this->assertSame( 1, substr_count( $description, 'noptin/get-subscriber-field-options' ) );
		$this->assertSame( 'Normal.', $prop->get_rest_schema()['description'] );
		remove_filter( 'hizzle_store_prop_abilities_description', $filter, 20 );
		$this->assertSame( 'Normal.', $prop->get_abilities_description( 'read' ) );
		$disable = static function ( $operations ) { return array_diff( $operations, array( 'field-options' ) ); };
		add_filter( 'noptin_read_abilities', $disable );
		$this->assertStringNotContainsString( 'get-subscriber-field-options', Hizzle\Store\Abilities::describe_field( $collection, $prop, 'Normal.' ) );
	}
	/** The direct getter owns lookup text and the last filter can replace all of it. */
	public function test_complete_description_and_legacy_wrapper() {
		$collection = noptin()->db()->store->get( 'subscribers' );
		$prop = new Hizzle\Store\Prop( 'noptin_subscribers', array( 'name' => 'description_fixture_choice', 'type' => 'VARCHAR', 'description' => 'Normal.', 'create_abilities_description' => 'Create choice.', 'enum' => array( 'A value with spaces' => 'A label' ) ) );
		$description = $prop->get_abilities_description( 'create' );
		$this->assertStringStartsWith( 'Create choice.', $description );
		$this->assertSame( 1, substr_count( $description, 'noptin/get-subscriber-field-options' ) );
		$this->assertSame( $description, Hizzle\Store\Abilities::describe_field( $collection, $prop, 'Normal.', 'create' ) );
		$this->assertSame( $prop->get_abilities_description( 'read', 'Legacy fallback.' ), Hizzle\Store\Abilities::describe_field( $collection, $prop, 'Legacy fallback.' ) );
		$this->assertSame( 'No property.', Hizzle\Store\Abilities::describe_field( $collection, null, 'No property.' ) );
		$received = array();
		$filter = static function ( $description, $operation, $actual ) use ( $prop, &$received ) {
			if ( $actual !== $prop ) return $description;
			$received[] = array( $description, $operation );
			return 'Full replacement.';
		};
		add_filter( 'hizzle_store_prop_abilities_description', $filter, 20, 3 );
		$this->assertSame( 'Full replacement.', $prop->get_abilities_description( 'create' ) );
		$this->assertSame( 'Full replacement.', Hizzle\Store\Abilities::describe_field( $collection, $prop, 'Normal.', 'create' ) );
		$this->assertCount( 2, $received );
		$this->assertStringContainsString( 'noptin/get-subscriber-field-options', $received[0][0] );
		$this->assertSame( 'create', $received[0][1] );
		remove_filter( 'hizzle_store_prop_abilities_description', $filter, 20 );
		$prop->is_tokens = true;
		$prop->enum = null;
		$this->assertStringEndsWith( 'New values are also accepted.', $prop->get_abilities_description() );
		$disable = static function ( $operations ) { return array_diff( $operations, array( 'field-options' ) ); };
		add_filter( 'noptin_read_abilities', $disable );
		$this->assertSame( 'Normal.', $prop->get_abilities_description() );
		remove_filter( 'noptin_read_abilities', $disable );
		$detached = new Hizzle\Store\Prop( 'unregistered_fixture', array( 'name' => 'choice', 'type' => 'VARCHAR', 'description' => 'Detached.', 'is_tokens' => true ) );
		$this->assertSame( 'Detached.', $detached->get_abilities_description() );
		$this->assertStringContainsString( 'noptin/get-subscriber-field-options', Hizzle\Store\Abilities::describe_field( $collection, $detached, 'Detached.' ) );
		$this->assertSame( 'Normal.', $prop->get_rest_schema()['description'] );
	}

}
