<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Subscriber defaults respect opt-in without turning imports into confirmation sends. */
class Test_Subscriber_Status_Default extends Noptin_Regression_Test_Case {
	/** @var int[] Test subscriber IDs. */
	private $ids = array();
	/** @var mixed Original collection status default. */
	private $original_default;
	/** @var array Original property and collection schema caches. */
	private $caches = array();
	/** @var bool Current simulated site setting. */
	private $optin = false;
	/** @var WP_REST_Server|null Original REST server. */
	private $server;
	/** @var array Original request-scoped import state. */
	private $batch_state;

	/** Isolate the clock-independent schema setting and capture mail locally. */
	public function set_up() {
		parent::set_up();
		$this->batch_state = array( array_key_exists( 'noptin_subscribers_batch_action', $GLOBALS ), $GLOBALS['noptin_subscribers_batch_action'] ?? null );
		$this->server = $GLOBALS['wp_rest_server'] ?? null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$collection = noptin()->db()->store->get( 'subscribers' );
		$this->original_default = $collection->get_prop( 'status' )->default;
		foreach ( array( $collection, $collection->get_prop( 'status' ) ) as $object ) {
			$property = new ReflectionProperty( $object, 'rest_schema' );
			$property->setAccessible( true );
			$this->caches[] = array( $object, $property, $property->getValue( $object ) );
		}
		add_filter( 'noptin_has_enabled_double_optin', array( $this, 'optin_setting' ) );
		add_filter( 'use_custom_noptin_double_optin_email', '__return_false' );
		Noptin_Test_Email_Sender::reset();
		Noptin_Test_Email_Sender::register();
	}

	/** Return the simulated setting. @return bool */
	public function optin_setting() { return $this->optin; }

	/** Rebuild the request schema as a fresh PHP request would after an option change. */
	private function configure( $enabled ) {
		$this->optin = $enabled;
		$definition = Hizzle\Noptin\Subscribers\Schema::add_to_schema( array() );
		$default = $definition['subscribers']['props']['status']['default'];
		$this->assertSame( $enabled ? 'pending' : 'subscribed', $default );
		noptin()->db()->store->get( 'subscribers' )->get_prop( 'status' )->default = $default;
		foreach ( $this->caches as $entry ) $entry[1]->setValue( $entry[0], null );
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/** Send a JSON-equivalent REST request and retain any created subscribers. */
	private function request( $method, $route, $fields ) {
		$request = new WP_REST_Request( $method, '/noptin/v1/subscribers' . $route );
		$request->set_body_params( $fields );
		$response = rest_do_request( $request );
		if ( ! $response->is_error() && ! empty( $response->get_data()['id'] ) ) $this->ids[] = $response->get_data()['id'];
		return $response;
	}

	/** Remove data and restore shared schema state. */
	public function tear_down() {
		foreach ( array_unique( $this->ids ) as $id ) {
			$subscriber = noptin_get_subscriber( $id );
			if ( $subscriber->exists() ) $subscriber->delete( true );
		}
		noptin()->db()->store->get( 'subscribers' )->get_prop( 'status' )->default = $this->original_default;
		foreach ( $this->caches as $entry ) $entry[1]->setValue( $entry[0], $entry[2] );
		$GLOBALS['wp_rest_server'] = $this->server;
		Noptin_Test_Email_Sender::unregister();
		noptin_flush_subscriber_caches();
		if ( $this->batch_state[0] ) {
			$GLOBALS['noptin_subscribers_batch_action'] = $this->batch_state[1];
		} else {
			unset( $GLOBALS['noptin_subscribers_batch_action'] );
		}
		parent::tear_down();
	}

	/** Omission follows the setting, explicit values win, and updates preserve status. */
	public function test_creation_and_partial_updates() {
		foreach ( array( false, true ) as $enabled ) {
			$this->configure( $enabled );
			Noptin_Test_Email_Sender::reset();
			$email = 'default+' . wp_generate_uuid4() . '@example.test';
			$response = $this->request( 'POST', '', array( 'email' => $email ) );
			$this->assertSame( 201, $response->get_status() );
			$record = $response->get_data();
			$this->assertSame( $enabled ? 'pending' : 'subscribed', $record['status'] );
			$this->assertSame( $enabled, ! empty( Noptin_Test_Email_Sender::$recipients ) );
			$updated = $this->request( 'PATCH', '/' . $record['id'], array( 'first_name' => 'Changed' ) );
			$this->assertSame( $record['status'], $updated->get_data()['status'] );
		}
		$this->configure( true );
		Noptin_Test_Email_Sender::reset();
		$response = $this->request( 'POST', '', array( 'email' => 'explicit+' . wp_generate_uuid4() . '@example.test', 'status' => 'subscribed' ) );
		$this->assertSame( 'subscribed', $response->get_data()['status'] );
		$this->assertEmpty( Noptin_Test_Email_Sender::$recipients );
	}

	/** Imports can inherit pending or explicitly select subscribed, without sending mail. */
	public function test_imports_remain_silent() {
		$this->configure( true );
		$emails = array( 'import-pending+' . wp_generate_uuid4() . '@example.test', 'import-subscribed+' . wp_generate_uuid4() . '@example.test' );
		$response = $this->request( 'POST', '/batch', array( 'import' => array( array( 'email' => $emails[0] ), array( 'email' => $emails[1], 'status' => 'subscribed' ) ) ) );
		$this->assertSame( 200, $response->get_status() );
		foreach ( $emails as $index => $email ) {
			$subscriber = noptin_get_subscriber( $email );
			$this->ids[] = $subscriber->get_id();
			$this->assertTrue( $subscriber->exists() );
			$this->assertSame( $index ? 'subscribed' : 'pending', $subscriber->get_status() );
		}
		$this->assertEmpty( Noptin_Test_Email_Sender::$recipients );
	}
}
