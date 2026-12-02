<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Segment discovery metadata follows the field manager's dynamic inventory. */
class Test_Subscriber_Segment_Discovery extends Noptin_Regression_Test_Case {

	/** Custom fields, empty inventories, Tags, and runtime exclusions share one classification. */
	public function test_dynamic_segment_descriptions() {
		$eligible = array( 'tags', 'discovery_list', 'discovery_multi', 'discovery_empty', 'discovery_hidden' );
		$excluded = array( 'status', 'language', 'confirmed', 'source', 'discovery_checkbox', 'another_checkbox', 'email', 'plain_text' );
		add_filter( 'noptin_custom_fields', static function ( $fields ) {
			foreach ( array( 'discovery_checkbox', 'another_checkbox' ) as $name ) {
				$fields[] = array( 'merge_tag' => $name, 'label' => $name, 'type' => 'checkbox' );
			}
			$fields[] = array( 'merge_tag' => 'discovery_hidden', 'label' => 'Hidden', 'type' => 'dropdown', 'visible' => false );
			return $fields;
		} );
		add_filter( 'noptin_subscriber_filters', static function ( $fields ) {
			foreach ( array( 'discovery_list', 'discovery_multi', 'discovery_empty', 'discovery_hidden', 'discovery_checkbox', 'another_checkbox', 'status', 'language', 'confirmed', 'source' ) as $name ) {
				$fields[ $name ] = array( 'label' => $name, 'is_multiple' => 'discovery_multi' === $name, 'options' => 'discovery_empty' === $name ? array() : array( 'Stored value with spaces' => 'Display label' ) );
			}
			return $fields;
		} );
		$collection = noptin()->db()->store->get( 'subscribers' );
		foreach ( array_merge( $eligible, $excluded ) as $name ) {
			$prop = new Hizzle\Store\Prop( 'noptin_subscribers', array( 'name' => $name, 'type' => 'VARCHAR', 'description' => 'Original description.', 'enum' => in_array( $name, array( 'email', 'plain_text' ), true ) ? null : array( 'Stored value with spaces' => 'Display label' ) ) );
			$schema = $prop->get_rest_schema();
			$this->assertSame( 'Original description.', $schema['description'] );
			foreach ( array( 'read', 'create', 'update', 'write', 'delete' ) as $operation ) {
				$description = $prop->get_abilities_description( $operation );
				if ( in_array( $name, $eligible, true ) ) {
					$marker = 'tags' === $name ? 'Built-in subscriber segment.' : 'Custom subscriber segment.';
					$this->assertStringStartsWith( $marker . ' Original description.', $description );
				} else {
					$this->assertStringStartsWith( 'Original description.', $description, $name );
				}
				if ( null !== $prop->enum ) {
					$this->assertSame( 1, substr_count( $description, 'noptin/get-subscriber-field-options' ) );
				} else {
					$this->assertSame( 'Original description.', $description );
				}
			}
			if ( in_array( $name, $eligible, true ) ) {
				$description = Hizzle\Store\Abilities::describe_field( $collection, $prop, 'Original filter.' );
				$this->assertStringContainsString( 'Original filter.', $description );
				$this->assertStringContainsString( '{"field":"' . $name . '"}', $description );
				$this->assertSame( 1, substr_count( $description, 'noptin/get-subscriber-field-options' ) );
			}
		}
		// Neither ordinary record nor query schemas gain ability-only guidance.
		$this->assertStringNotContainsString( 'subscriber segment.', $collection->get_rest_schema()['properties']['tags']['description'] );
		$this->assertStringNotContainsString( 'subscriber segment.', $collection->get_query_schema()['tags']['description'] );
	}

	/** Registered read and write abilities retain segment markers and a single values lookup. */
	public function test_registered_ability_schemas() {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The WordPress Abilities API is required.' );
		}
		foreach ( array( 'create-subscriber', 'update-subscriber' ) as $slug ) {
			$schema = wp_get_ability( 'noptin/' . $slug )->get_input_schema();
			if ( 'update-subscriber' === $slug ) $schema = $schema['properties']['fields'];
			$this->assertStringStartsWith( 'Built-in subscriber segment.', $schema['properties']['tags']['description'] );
			$this->assertSame( 1, substr_count( $schema['properties']['tags']['description'], 'noptin/get-subscriber-field-options' ) );
			$this->assertStringNotContainsString( 'subscriber segment.', $schema['properties']['status']['description'] );
		}
		$bulk = wp_get_ability( 'noptin/bulk-update-subscribers' )->get_input_schema();
		$this->assertStringStartsWith( 'Built-in subscriber segment.', $bulk['properties']['bulk_update']['properties']['tags']['description'] );
		foreach ( array( 'list-subscribers', 'aggregate-subscribers' ) as $slug ) {
			$schema = wp_get_ability( 'noptin/' . $slug )->get_input_schema();
			if ( 'update-subscriber' === $slug ) $schema = $schema['properties']['fields'];
			foreach ( array( 'tags', 'tags_not' ) as $name ) {
				$this->assertStringStartsWith( 'Built-in subscriber segment.', $schema['properties'][ $name ]['description'] );
				$this->assertSame( 1, substr_count( $schema['properties'][ $name ]['description'], 'noptin/get-subscriber-field-options' ) );
				$this->assertStringContainsString( '{"field":"tags"}', $schema['properties'][ $name ]['description'] );
			}
			$this->assertStringNotContainsString( 'subscriber segment.', $schema['properties']['status']['description'] );
		}
		$selector = wp_get_ability( 'noptin/get-subscriber' )->get_input_schema();
		$this->assertSame( noptin()->db()->store->get( 'subscribers' )->get_prop( 'id' )->get_abilities_description( 'read' ), $selector['properties']['id']['description'] );
		$output = wp_get_ability( 'noptin/get-subscriber' )->get_output_schema();
		$this->assertStringStartsWith( 'Built-in subscriber segment.', $output['properties']['tags']['description'] );
		$this->assertSame( 1, substr_count( $output['properties']['tags']['description'], 'noptin/get-subscriber-field-options' ) );
	}
}
