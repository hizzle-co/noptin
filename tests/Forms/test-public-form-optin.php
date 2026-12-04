<?php
/** Regression coverage for third-party public subscription fields. */

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Tests the real CF7 mapping path and shared string-source policy. */
class Test_Public_Form_Optin extends Noptin_Regression_Test_Case {

	/** @var array Created subscriber IDs. */
	private $subscriber_ids = array();

	/** @var int Built-in confirmation attempts. */
	private $confirmations = 0;

	/** Sets up policy and prevents actual confirmation delivery. */
	public function set_up() {
		parent::set_up();
		add_filter( 'get_noptin_option_double_optin', '__return_true' );
		add_filter( 'use_custom_noptin_double_optin_email', '__return_false' );
		add_filter( 'noptin_disable_cookies', '__return_true' );
		add_filter( 'noptin_should_send_double_optin_email', array( $this, 'count_confirmation' ) );
		require_once dirname( __DIR__, 2 ) . '/build/Integrations/Contact_Form_7/Main.php';
	}

	/** Counts confirmation attempts without sending email. @return bool */
	public function count_confirmation() {
		++$this->confirmations;
		return false;
	}

	/** Removes custom-table records before restoring shared test state. */
	public function tear_down() {
		foreach ( array_unique( $this->subscriber_ids ) as $id ) {
			noptin_get_subscriber( $id )->delete();
		}
		parent::tear_down();
	}

	/**
	 * Submits hostile values through an actual saved CF7 field mapping.
	 *
	 * @param string|null $email Existing address, or null for a new contact.
	 * @return \Hizzle\Noptin\Subscribers\Subscriber
	 */
	private function submit( $email = null ) {
		$class = new ReflectionClass( \Hizzle\Noptin\Integrations\Contact_Form_7\Main::class );
		$integration = $class->newInstanceWithoutConstructor();
		$form_id = self::factory()->post->create();
		$data = array( 'email' => $email ?? 'cf7-optin-' . wp_generate_uuid4() . '@example.test', 'first_name' => 'Mapped name', 'status' => 'subscribed', 'confirmed' => '1', 'active' => '1', 'source' => 'spoofed', 'confirmed::add' => '1', 'source::add' => 'spoofed' );
		update_post_meta( $form_id, 'noptin_settings', array( 'custom_fields' => array_combine( array_keys( $data ), array_keys( $data ) ) ) );
		$form = new class( $form_id ) {
			/** @var int Form identifier. */
			private $form_id;
			/** Stores the fixture identifier. @param int $form_id Form identifier. */
			public function __construct( $form_id ) { $this->form_id = $form_id; }
			/** Returns the fixture identifier. @return int */
			public function id() { return $this->form_id; }
		};
		$method = $class->getMethod( 'maybe_add_subscriber' );
		$method->setAccessible( true );
		$method->invoke( $integration, $form, $data );
		$record = noptin_get_subscriber( $data['email'] );
		$this->subscriber_ids[] = $record->get_id();
		$this->assertTrue( $record->exists() );
		return $record;
	}

	/** Tests legacy mappings and privileged visitors cannot bypass global DOI. */
	public function test_mapping_choices_and_submitted_state() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$class = new ReflectionClass( \Hizzle\Noptin\Integrations\Contact_Form_7\Main::class );
		$choices = wp_list_pluck( $class->newInstanceWithoutConstructor()->get_map_fields(), 'name' );
		$this->assertNotContains( 'status', $choices );
		$this->assertNotContains( 'confirmed', $choices );
		$this->assertArrayHasKey( 'status', get_editable_noptin_subscriber_fields() );
		$record = $this->submit();
		$this->assertSame( 'pending', $record->get_status() );
		$this->assertFalse( (bool) $record->get_confirmed() );
		$this->assertSame( 'Contact Form 7', $record->get_source() );
		$this->assertSame( 'Mapped name', $record->get( 'first_name' ) );
		$this->assertSame( 1, $this->confirmations );
	}

	/** Tests source overrides and preserves explicit programmatic states. */
	public function test_source_policy_and_programmatic_overrides() {
		$policy = static function ( $override, $source ) {
			return 'Contact Form 7' === $source ? false : $override;
		};
		add_filter( 'noptin_source_double_optin_override', $policy, 10, 2 );
		$record = $this->submit();
		$this->assertSame( 'subscribed', $record->get_status() );
		$this->assertFalse( (bool) $record->get_confirmed() );
		$this->assertSame( 0, $this->confirmations );
		remove_filter( 'noptin_source_double_optin_override', $policy, 10 );
		add_filter( 'get_noptin_option_double_optin', '__return_false', 20 );
		$this->assertSame( 'subscribed', $this->submit()->get_status() );
		add_filter( 'noptin_source_double_optin_override', '__return_true' );
		$this->assertSame( 'pending', $this->submit()->get_status() );
		$id = add_noptin_subscriber( array( 'email' => 'trusted-' . wp_generate_uuid4() . '@example.test', 'source' => 'Contact Form 7', 'status' => 'subscribed', 'confirmed' => true ) );
		$this->subscriber_ids[] = $id;
		$this->assertSame( 'subscribed', noptin_get_subscriber( $id )->get_status() );
		$this->assertTrue( (bool) noptin_get_subscriber( $id )->get_confirmed() );
	}

	/** Tests updates preserve existing contacts' subscription state. */
	public function test_existing_contacts_cannot_be_confirmed_by_mapped_values() {
		add_filter( 'noptin_update_existing_subscriber', '__return_true' );
		foreach ( array( 'subscribed', 'pending', 'unsubscribed' ) as $status ) {
			$record = $this->submit();
			update_noptin_subscriber( $record->get_id(), array( 'status' => $status ) );
			$before = $this->confirmations;
			$updated = $this->submit( $record->get_email() );
			$this->assertSame( $record->get_id(), $updated->get_id() );
			$this->assertSame( $status, $updated->get_status() );
			$this->assertFalse( (bool) $updated->get_confirmed() );
			$this->assertSame( $before, $this->confirmations );
		}
	}
}
