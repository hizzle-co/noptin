<?php

namespace Hizzle\Noptin\Tests\Automation_Rules;

use Hizzle\Noptin\Emails\Email;
use Hizzle\Noptin\Objects\Store;
use Hizzle\Noptin\Subscribers\Records;
use WP_UnitTestCase;

/**
 * Tests subscriber-triggered automated emails.
 */
class Test_Subscriber_Email_Trigger extends WP_UnitTestCase {

	/**
	 * Campaign IDs created by a test.
	 *
	 * @var int[]
	 */
	private $campaign_ids = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'pre_option_noptin_helper_data', array( $this, 'license_options' ) );
		add_filter( 'pre_transient_noptin_license_subscriber-email-test', array( $this, 'license_response' ) );

		noptin()->db()->delete_all( 'automation_rules' );
		noptin()->db()->delete_all( 'subscribers' );
		noptin()->db()->delete_all( 'tasks' );
		\Noptin_Test_Email_Sender::reset();
		\Noptin_Test_Email_Sender::register();
	}

	public function tear_down() {
		\Noptin_Test_Email_Sender::unregister();
		\Noptin_Test_Email_Sender::reset();

		foreach ( $this->campaign_ids as $campaign_id ) {
			wp_delete_post( $campaign_id, true );
		}

		noptin()->db()->delete_all( 'automation_rules' );
		noptin()->db()->delete_all( 'subscribers' );
		noptin()->db()->delete_all( 'tasks' );

		remove_filter( 'pre_option_noptin_helper_data', array( $this, 'license_options' ) );
		remove_filter( 'pre_transient_noptin_license_subscriber-email-test', array( $this, 'license_response' ) );
		parent::tear_down();
	}

	/** Supply a disposable key for Premium subscriber-triggered email fixtures. @return array */
	public function license_options() {
		return array( 'license_key' => 'subscriber-email-test' );
	}

	/** Supply verified cached entitlement without network access. @return object */
	public function license_response() {
		return (object) array( 'is_active' => true, 'is_active_on_site' => true, 'has_expired' => false );
	}

	public function test_defaults_ignore_unsaved_email_without_matching_subtype() {
		$email = new Email( array( 'type' => 'automation' ) );

		$this->assertSame( '', $email->get( 'missing_property' ) );
	}

	public function test_get_sub_type_uses_only_the_sub_type_filter() {
		$property_filter_calls = 0;
		$property_filter       = function ( $value, $key ) use ( &$property_filter_calls ) {
			if ( 'automation_type' === $key ) {
				++$property_filter_calls;
			}

			return $value;
		};
		$sub_type_filter       = function () {
			return 'filtered_sub_type';
		};

		add_filter( 'noptin_get_email_prop', $property_filter, 1000, 2 );
		add_filter( 'noptin_automation_email_sub_type_original_sub_type', $sub_type_filter );

		try {
			$email = new Email(
				array(
					'type'            => 'automation',
					'automation_type' => 'original_sub_type',
				)
			);

			$this->assertSame( 'filtered_sub_type', $email->get_sub_type() );
			$this->assertSame( 0, $property_filter_calls );
		} finally {
			remove_filter( 'noptin_get_email_prop', $property_filter, 1000 );
			remove_filter( 'noptin_automation_email_sub_type_original_sub_type', $sub_type_filter );
		}
	}

	public function test_subscriber_merge_tags_use_trigger_subscriber_for_specific_recipients() {
		$recipient_email = 'recipient@example.com';
		$trigger_email   = 'new-subscriber@example.com';

		$campaign = new Email(
			array(
				'author'  => 1,
				'type'    => 'automation',
				'status'  => 'publish',
				'name'    => 'Subscriber status email test',
				'subject' => 'Welcome [[subscriber.email]]',
				'content' => 'Triggered for [[subscriber.email]] ([[subscriber.name]])',
				'options' => array(
					'automation_type' => 'automation_rule_noptin_subscriber_status_set_to_subscribed',
					'email_sender'    => 'manual_recipients',
					'recipients'      => $recipient_email,
					'email_type'      => 'normal',
					'content_normal'  => 'Triggered for [[subscriber.email]] ([[subscriber.name]])',
					'template'        => 'paste',
				),
			)
		);
		// Authorize campaign activation, then exercise the subscriber event in its
		// original background context rather than relaxing publication checks.
		$original_user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		try {
			$campaign->save();
		} finally {
			wp_set_current_user( $original_user );
		}
		$this->campaign_ids[] = $campaign->id;

		$rule = noptin_get_automation_rule( (int) $campaign->get( 'automation_rule' ) );
		$this->assertFalse( is_wp_error( $rule ) );
		$this->assertTrue( $rule->exists() );
		$this->assertSame( 'noptin_subscriber_status_set_to_subscribed', $rule->get_trigger_id() );
		$this->assertSame( 'email', $rule->get_action_id() );
		$this->assertSame( $campaign->id, (int) $rule->get_action_setting( 'automated_email_id' ) );

		$subscriber_collection = Store::get( 'subscriber' );
		$this->assertInstanceOf( Records::class, $subscriber_collection );

		// The fixed recipient is test data, not the event that should run the automation.
		remove_action( 'noptin_subscriber_status_set_to_subscribed', array( $subscriber_collection, 'subscriber_state_changed' ), 11 );
		try {
			add_noptin_subscriber(
				array(
					'email'  => $recipient_email,
					'name'   => 'Fixed Recipient',
					'status' => 'subscribed',
				)
			);
		} finally {
			add_action( 'noptin_subscriber_status_set_to_subscribed', array( $subscriber_collection, 'subscriber_state_changed' ), 11, 2 );
		}

		// This fixture tests the later subscribed event, not pending confirmation delivery.
		add_filter( 'noptin_should_send_double_optin_email', '__return_false' );
		$subscriber_id = add_noptin_subscriber(
			array(
				'email'  => $trigger_email,
				'name'   => 'Trigger Subscriber',
				'status' => 'pending',
			)
		);
		remove_filter( 'noptin_should_send_double_optin_email', '__return_false' );
		$subscriber    = noptin_get_subscriber( $subscriber_id );
		$trigger_args  = function ( $args, $trigger ) use ( $rule, $subscriber_id ) {
			// Other subscriber events (including send-stat updates) must not run this rule.
			if ( $trigger->get_id() === $rule->get_trigger_id() && (int) ( $args['subject_id'] ?? 0 ) === (int) $subscriber_id ) {
				$args['rule_id'] = $rule->get_id();
			}
			return $args;
		};

		add_filter( 'noptin_automation_trigger_args', $trigger_args, 10, 2 );
		try {
			$subscriber->set_status( 'subscribed' );
			$subscriber->save();
		} finally {
			remove_filter( 'noptin_automation_trigger_args', $trigger_args );
		}

		$this->assertSame( array( $recipient_email ), \Noptin_Test_Email_Sender::$recipients );
		$this->assertSame( 'Welcome ' . $trigger_email, \Noptin_Test_Email_Sender::$subject );
		$this->assertStringContainsString( 'Triggered for ' . $trigger_email . ' (Trigger Subscriber)', \Noptin_Test_Email_Sender::$message );
		$this->assertStringNotContainsString( 'Fixed Recipient', \Noptin_Test_Email_Sender::$message );
	}
}
