<?php

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Emails\Email;
use Hizzle\Noptin\Emails\Main;
use Hizzle\Noptin\Emails\REST;

/** Sent tests must personalize for their destination rather than the editor. */
class Test_Test_Email_Identity extends Noptin_Regression_Test_Case {

	/** An empty collection reports missing data without creating a subscriber. */
	public function test_empty_collection_reports_missing_sample() {
		noptin()->db()->delete_all( 'subscribers' );
		wp_set_current_user( 0 );
		$_GET = $_COOKIE = array();
		$email = new Email( array( 'type' => 'newsletter', 'options' => array( 'email_sender' => 'noptin' ) ) );
		$email->prepare_preview( 'preview', array( 'email' => 'missing@example.test' ) );
		$this->assertArrayNotHasKey( 'subscriber', Main::$current_email_recipient );
		$this->assertStringContainsString( 'No matching or sample record', Main::$current_email_recipient['test_data_notices']['subscriber'] );
		$this->assertFalse( noptin_get_subscriber( 'missing@example.test' )->exists() );
	}

	/** Other People senders retain their own lookup and populate only their own context. */
	public function test_customer_sender_uses_its_people_lookup_only() {
		$editor = self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'editor@example.test' ) );
		$customer = self::factory()->user->create( array( 'user_email' => 'customer@example.test', 'first_name' => 'Customer destination' ) );
		wp_set_current_user( $editor );
		$collection = new class extends \Hizzle\Noptin\Objects\Users {
			/** Register a customer-like People sender using real WordPress person records. */
			public function __construct() {
				parent::__construct( 'test_customer', 'Test customers', 'Test customer' );
				$this->email_sender = 'test_customers';
				add_action( 'noptin_init_current_email_recipient', array( $this, 'prepare_email_test_sender_data' ) );
			}
		};
		$registry = new ReflectionProperty( \Hizzle\Noptin\Objects\Store::class, 'collections' );
		$registry->setAccessible( true );
		$original = $registry->getValue();
		\Hizzle\Noptin\Objects\Store::add( $collection );
		$email = new Email( array( 'type' => 'newsletter', 'options' => array( 'email_sender' => 'test_customers', 'manual_recipients_ids' => array( $editor ) ) ) );
		try {
			$email->prepare_preview( 'preview', array( 'email' => 'customer@example.test', 'subscriber' => 123, 'user' => $editor ) );
			$this->assertSame( $customer, Main::$current_email_recipient['test_customer'] );
			$this->assertArrayNotHasKey( 'subscriber', Main::$current_email_recipient );
			$this->assertArrayNotHasKey( 'user', Main::$current_email_recipient );
			$this->assertEmpty( Main::$current_email_recipient['test_data_notices'] ?? array() );
			$email->prepare_preview( 'preview', array( 'email' => 'unknown@example.test' ) );
			$this->assertSame( $editor, Main::$current_email_recipient['test_customer'] );
			$this->assertStringContainsString( 'editor@example.test', Main::$current_email_recipient['test_data_notices']['test_customer'] );
		} finally {
			$registry->setValue( null, $original );
		}
	}

	/** Person-trigger previews share email selection, including missing/unsubscribed contacts. */
	public function test_automation_subjects_use_matching_records_and_scoped_samples() {
		$editor = self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'automation-editor@example.test' ) );
		$target = self::factory()->user->create( array( 'user_email' => 'automation-target@example.test' ) );
		wp_set_current_user( $editor );
		$subscriber = add_noptin_subscriber( array( 'email' => 'automation-target@example.test', 'status' => 'unsubscribed' ) );
		$rule = new \Hizzle\Noptin\Automation_Rules\Automation_Rule();
		$users = \Hizzle\Noptin\Objects\Store::get( 'user' );
		$subscribers = \Hizzle\Noptin\Objects\Store::get( 'subscriber' );
		Main::$current_email_recipient = array( 'email' => 'automation-target@example.test', 'mode' => 'preview' );
		$args = $users->get_test_args( $rule );
		$this->assertSame( $target, $args['subject_id'] );
		$this->assertArrayNotHasKey( 'subscriber', Main::$current_email_recipient );
		$this->assertEmpty( Main::$current_email_recipient['test_data_notices'] ?? array() );
		Main::$current_email_recipient = array( 'email' => 'automation-target@example.test', 'mode' => 'preview' );
		$args = $subscribers->get_test_args( $rule );
		$this->assertSame( $subscriber, $args['subject_id'] );
		$this->assertArrayNotHasKey( 'user', Main::$current_email_recipient );
		$this->assertSame( 'unsubscribed', noptin_get_subscriber( $subscriber )->get_status() );
		Main::$current_email_recipient = array( 'email' => 'unknown@example.test', 'mode' => 'preview' );
		$args = $users->get_test_args( $rule );
		$this->assertSame( $editor, $args['subject_id'] );
		$this->assertNotEmpty( Main::$current_email_recipient['test_data_notices']['user'] );
	}

	/** Non-person event fixtures identify their sample instead of implying an actual event. */
	public function test_event_preview_identifies_sample_record() {
		$author = self::factory()->user->create();
		$post = self::factory()->post->create( array( 'post_author' => $author, 'post_status' => 'publish', 'post_title' => 'Sample event post' ) );
		$collection = \Hizzle\Noptin\Objects\Store::get( 'post' );
		$trigger = new \Hizzle\Noptin\Objects\Trigger( 'publish', array( 'subject' => 'post_author' ), $collection );
		$rule = new \Hizzle\Noptin\Automation_Rules\Automation_Rule();
		Main::$current_email_recipient = array( 'email' => 'preview@example.test', 'mode' => 'preview' );
		$tags = $trigger->get_test_smart_tags( $rule );
		$this->assertInstanceOf( \Hizzle\Noptin\Automation_Rules\Smart_Tags::class, $tags );
		$this->assertStringContainsString( 'ID ' . $post, Main::$current_email_recipient['test_data_notices']['post'] );
		$this->assertArrayNotHasKey( 'subscriber', Main::$current_email_recipient );
	}

	/** Provide destinations and competing preview sample selections. */
	public function destination_cases() {
		return array(
			'existing subscriber' => array( true, false ),
			'existing subscriber with selected sample' => array( true, true ),
			'unknown address' => array( false, false ),
			'unknown address with selected sample' => array( false, true ),
			'unsubscribed subscriber' => array( true, false, 'unsubscribed' ),
		);
	}

	/**
	 * Exercise the test-send endpoint with captured transport and conflicting identities.
	 *
	 * @dataProvider destination_cases
	 * @param bool $known Whether the destination has subscriber and user records.
	 * @param bool $selected Whether a different subscriber is selected in the campaign.
	 * @param string $status Destination subscription status.
	 */
	public function test_destination_owns_personalized_data( $known, $selected, $status = 'subscribed' ) {
		$editor_email = 'test-editor@example.test';
		$target_email = 'test-destination@example.test';
		$editor_id = self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => $editor_email ) );
		wp_set_current_user( $editor_id );
		$editor_subscriber = add_noptin_subscriber( array( 'email' => $editor_email, 'first_name' => 'Editor', 'status' => 'subscribed' ) );
		$target_subscriber = $known ? add_noptin_subscriber( array( 'email' => $target_email, 'first_name' => 'Destination', 'status' => $status ) ) : false;
		if ( $known ) {
			update_noptin_subscriber_meta( $target_subscriber, 'test_custom', 'Destination custom value' );
		}
		update_noptin_subscriber_meta( $editor_subscriber, 'test_custom', 'Editor custom value' );
		$target_user = $known ? self::factory()->user->create( array( 'user_email' => $target_email ) ) : 0;
		$editor_key = noptin_get_subscriber( $editor_subscriber )->get_confirm_key();
		$_GET = array();
		$_COOKIE = array( 'noptin_email_subscribed' => $editor_key );
		add_filter( 'get_noptin_option_manage_preferences_url', static function () { return home_url( '/preferences/' ); } );
		$email = new Email( array(
			'type' => 'newsletter',
			'status' => 'draft',
			'name' => 'Test identity regression',
			'subject' => 'Test identity regression',
			'options' => array(
				'email_sender' => 'noptin',
				'email_type' => 'normal',
				'template' => 'paste',
				'manual_recipients_ids' => $selected ? array( $editor_subscriber ) : array(),
				'content_normal' => '<p>[[subscriber.first_name]] [[subscriber.meta key="test_custom"]]</p><a href="[[manage_preferences_url]]">Preferences</a>',
			),
		) );
		$email->save();
		$this->assertTrue( $email->exists() );
		Noptin_Test_Email_Sender::register();
		Noptin_Test_Email_Sender::reset();
		try {
			$request = new WP_REST_Request( 'POST' );
			$request->set_param( 'id', $email->id );
			$request->set_param( 'email', $target_email );
			$response = ( new REST( 'noptin-campaign' ) )->send_test_email( $request );
			$this->assertNotWPError( $response );
			$this->assertTrue( $response->get_data()['success'] );
			$this->assertArrayNotHasKey( 'user', Main::$current_email_recipient, 'A subscriber sender must not populate the unrelated user collection.' );
			$this->assertSame( array( $target_email ), Noptin_Test_Email_Sender::$recipients );
			if ( $known ) {
				$this->assertSame( $target_subscriber, Main::$current_email_recipient['subscriber'] );
				$this->assertStringNotContainsString( $editor_key, Noptin_Test_Email_Sender::$message );
				$this->assertStringContainsString( 'Destination', Noptin_Test_Email_Sender::$message );
				$this->assertStringContainsString( 'Destination custom value', Noptin_Test_Email_Sender::$message );
				$this->assertStringContainsString( 'noptin_key=' . noptin_get_subscriber( $target_subscriber )->get_confirm_key(), Noptin_Test_Email_Sender::$message );
				$this->assertSame( $status, noptin_get_subscriber( $target_subscriber )->get_status() );
				if ( 'unsubscribed' === $status ) {
					$this->assertStringContainsString( 'unsubscribed', implode( ' ', $response->get_data()['notices'] ) );
					$live_result = $email->send_to( array( 'email' => $target_email, 'subscriber' => $target_subscriber ), false );
					$this->assertWPError( $live_result, 'The regular delivery path must still reject unsubscribed recipients.' );
				}
			} else {
				$this->assertSame( $editor_subscriber, Main::$current_email_recipient['subscriber'] );
				$this->assertStringContainsString( $editor_key, Noptin_Test_Email_Sender::$message );
				$this->assertStringContainsString( 'Editor custom value', Noptin_Test_Email_Sender::$message );
				$this->assertStringContainsString( $editor_email, implode( ' ', $response->get_data()['notices'] ) );
				$this->assertStringContainsString( 'sample data', implode( ' ', $response->get_data()['notices'] ) );
			}

			// Browser previews use exactly the same record selection and show sample notices.
			$email->prepare_preview( 'preview', array( 'email' => $target_email, 'user' => $editor_id, 'subscriber' => $editor_subscriber ) );
			$this->assertSame( $known ? $target_subscriber : $editor_subscriber, Main::$current_email_recipient['subscriber'] );
			$this->assertArrayNotHasKey( 'user', Main::$current_email_recipient );
			$this->assertArrayNotHasKey( 'subscription', Main::$current_email_recipient['test_data_notices'] ?? array() );
			if ( ! $known ) {
				$controls = new ReflectionMethod( \Hizzle\Noptin\Emails\Preview::class, 'add_preview_controls' );
				$controls->setAccessible( true );
				$this->assertStringContainsString( $editor_email, $controls->invoke( null, '<html><body>Preview</body></html>', false ) );
			}
		} finally {
			Noptin_Test_Email_Sender::unregister();
			wp_delete_post( $email->id, true );
		}
	}
}
