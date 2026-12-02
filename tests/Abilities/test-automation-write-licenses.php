<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Premium checks belong to record saves, including internal and inherited writes. */
class Test_Automation_Write_Licenses extends Noptin_Regression_Test_Case {
	/** @var object|WP_Error Simulated cached entitlement. */
	private $license;
	/** @var int[] Rule IDs created by the test. */
	private $ids = array();
	/** @var array Event flags restored after each test. */
	private $events = array();

	/** Prepare a locally verified license and track mutable event fixtures. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->license = (object) array( 'is_active' => true, 'is_active_on_site' => true, 'has_expired' => false );
		add_filter( 'pre_option_noptin_helper_data', array( $this, 'license_options' ) );
		add_filter( 'pre_transient_noptin_license_write-test', array( $this, 'license_response' ) );
		foreach ( array( Hizzle\Noptin\Automation_Rules\Actions\Main::get( 'path' ), Hizzle\Noptin\Automation_Rules\Triggers\Main::get( 'noptin_subscriber_added_to_tags' ) ) as $event ) {
			$this->events[] = array( $event, $event->forcePremium, $event->integration, $event->connection );
		}
	}
	/** Provide a disposable cached key. @return array */
	public function license_options() { return array( 'license_key' => 'write-test' ); }
	/** Supply the current entitlement. @return object|WP_Error */
	public function license_response() { return $this->license; }

	/** Construct one inactive workflow step. @return Hizzle\Noptin\Automation_Rules\Automation_Rule */
	private function rule( $action = 'path', $parent = 0 ) {
		$rule = noptin_get_automation_rule( 0 );
		$rule->set_props( array( 'trigger_id' => 'noptin_subscriber_added_to_tags', 'action_id' => $action, 'parent_id' => $parent, 'status' => 0, 'workflow_name' => 'Original' ) );
		return $rule;
	}

	/** Save and retain a valid fixture. @return int */
	private function save( $rule ) {
		$id = $rule->save();
		$this->assertNotWPError( $id );
		$this->ids[] = $id;
		return $id;
	}

	/** Remove fixtures and restore event registrations. */
	public function tear_down() {
		foreach ( $this->events as $entry ) {
			$entry[0]->forcePremium = $entry[1];
			$entry[0]->integration = $entry[2];
			$entry[0]->connection = $entry[3];
		}
		foreach ( array_reverse( $this->ids ) as $id ) {
			$rule = noptin_get_automation_rule( $id );
			if ( ! is_wp_error( $rule ) && $rule->exists() ) $rule->delete();
		}
		parent::tear_down();
	}

	/** Unlicensed, inactive, expired, deactivated, and failed verification cannot save Premium events. */
	public function test_direct_saves_enforce_entitlement() {
		foreach ( array( (object) array(), (object) array( 'is_active' => false ), (object) array( 'is_active' => true, 'is_active_on_site' => true, 'has_expired' => true ), (object) array( 'is_active' => true, 'is_active_on_site' => false ), new WP_Error( 'license_unavailable', 'Unavailable' ) ) as $license ) {
			$this->license = $license;
			$rule = $this->rule( 'loop' );
			$error = $rule->save();
			$this->assertWPError( $error );
			$this->assertSame( 'noptin_premium_event', $error->get_error_code() );
			$this->assertSame( 0, $rule->get_id() );
			$this->save( $this->rule() );
		}
	}

	/** Trigger flags and catalog/connection ownership share the discovery decision. */
	public function test_trigger_and_owner_requirements() {
		$this->license = new WP_Error( 'no_license', 'No license' );
		$trigger = $this->events[1][0];
		$trigger->forcePremium = true;
		$this->assertWPError( $this->rule()->save() );
		$trigger->forcePremium = false;
		$action = $this->events[0][0];
		$action->connection = 'fixture_connection';
		$this->assertWPError( $this->rule()->save() );
		$action->connection = null;
		$action->integration = 'fixture_owner';
		$catalog = array( 'slug' => 'fixture-owner', 'plan' => 'premium' );
		add_filter( 'noptin_get_all_known_integrations', static function ( $addons ) use ( &$catalog ) { $addons[] = $catalog; return $addons; } );
		$this->assertTrue( $action->requires_premium() );
		$this->assertWPError( $this->rule()->save() );
		// A freemium owner does not lock its free events, only catalog-marked Premium events.
		$catalog = array( 'slug' => 'fixture-owner', 'plan' => 'freemium', 'actions' => array( array( array( 'id' => 'path', 'premium' => true ) ) ) );
		$this->assertTrue( $action->requires_premium() );
		$this->assertWPError( $this->rule()->save() );
		$catalog['actions'][0][0]['premium'] = false;
		$this->assertFalse( $action->requires_premium() );
		$this->save( $this->rule() );
	}

	/** An unlicensed root update cannot activate or modify existing Premium descendants. */
	public function test_parent_propagation_rejects_before_any_save() {
		$root = $this->rule();
		$root_id = $this->save( $root );
		$child_id = $this->save( $this->rule( 'loop', $root_id ) );
		$this->license = new WP_Error( 'no_license', 'No license' );
		$root->set_props( array( 'status' => 1, 'workflow_name' => 'Rejected' ) );
		$this->assertWPError( $root->save() );
		global $wpdb;
		$table = noptin()->db()->store->get( 'automation_rules' )->get_db_table_name();
		$this->assertSame( 'Original', $wpdb->get_var( $wpdb->prepare( "SELECT workflow_name FROM `$table` WHERE id=%d", $root_id ) ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT status FROM `$table` WHERE id=%d", $child_id ) ) );
	}

	/** REST and the generic ability both reach the record-level license guard. */
	public function test_rest_and_ability_writes() {
		$this->license = new WP_Error( 'no_license', 'No license' );
		$request = new WP_REST_Request( 'POST', '/noptin/v1/automation_rules' );
		$request->set_body_params( array( 'trigger_id' => 'noptin_subscriber_added_to_tags', 'action_id' => 'loop', 'status' => 0 ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		if ( function_exists( 'wp_get_ability' ) ) {
			$this->assertWPError( wp_get_ability( 'noptin/create-automation-rule' )->execute( array( 'trigger_id' => 'noptin_subscriber_added_to_tags', 'action_id' => 'loop', 'status' => 0 ) ) );
			$schema = wp_get_ability( 'noptin/get-automation-rule-collection-schema' )->execute( array() );
			$this->assertArrayHasKey( 'event_discovery', $schema['important_info'] );
			$this->assertArrayHasKey( 'workflow_creation', $schema['important_info']['operations']['create'] );
			$this->assertArrayHasKey( 'workflow_updates', $schema['important_info']['operations']['update'] );
		}
	}
}
