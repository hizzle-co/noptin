<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Subscriber records determine eligibility for every recipient source. */
class Test_Subscriber_Consent extends Noptin_Regression_Test_Case {
	/** Allow fixtures to exercise blocked statuses and ordinary subscription transitions. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** @return array Active and suppressed subscriber states. */
	public function statuses() {
		return array(
			'subscribed' => array( 'subscribed', false ),
			'pending' => array( 'pending', true ),
			'unsubscribed' => array( 'unsubscribed', true ),
			'bounced' => array( 'bounced', true ),
			'complained' => array( 'complained', true ),
			'blocked' => array( 'blocked', true ),
		);
	}

	/**
	 * Both public helpers use the record even when legacy account meta disagrees.
	 * @dataProvider statuses
	 * @param string $status Subscriber status.
	 * @param bool $suppressed Expected sending suppression.
	 */
	public function test_status_is_authoritative( $status, $suppressed ) {
		$email = 'consent-' . $status . '@example.test';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );
		update_user_meta( $user_id, 'noptin_unsubscribed', 'unsubscribed' );
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => $status ) );
		$this->assertIsInt( $id );
		$this->assertSame( $suppressed, noptin_is_email_unsubscribed( $email ) );
		$this->assertSame( $suppressed, noptin_is_wp_user_unsubscribed( $user_id ) );
		$this->assertSame( 'unsubscribed', get_user_meta( $user_id, 'noptin_unsubscribed', true ) );
		delete_user_meta( $user_id, 'noptin_unsubscribed' );
		$this->assertSame( $suppressed, noptin_is_email_unsubscribed( $email ) );
		$this->assertSame( $suppressed, noptin_is_wp_user_unsubscribed( $user_id ) );
	}

	/** An address edit must not expose stale account-level opt-outs for an active subscriber. */
	public function test_email_change_to_flagged_wordpress_account_stays_eligible() {
		$user_id = self::factory()->user->create( array( 'user_email' => 'consent-after@example.test' ) );
		update_user_meta( $user_id, 'noptin_unsubscribed', 'unsubscribed' );
		$id = add_noptin_subscriber( array( 'email' => 'consent-before@example.test', 'status' => 'subscribed', 'confirmed' => true ) );
		$this->assertIsInt( $id );
		$subscriber = noptin_get_subscriber( $id );
		$subscriber->set_email( 'consent-after@example.test' );
		$this->assertNotWPError( $subscriber->save() );
		$this->assertTrue( noptin_get_subscriber( $id )->is_active() );
		$this->assertFalse( noptin_is_email_unsubscribed( 'consent-after@example.test' ) );
		$this->assertFalse( noptin_is_wp_user_unsubscribed( $user_id ) );
		$this->assertSame( 'unsubscribed', get_user_meta( $user_id, 'noptin_unsubscribed', true ) );
	}

	/** Status transitions and compatibility callers must never write or delete user meta. */
	public function test_status_changes_do_not_synchronize_user_meta() {
		$email = 'consent-transitions@example.test';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
		$this->assertIsInt( $id );
		foreach ( array( false, true ) as $has_legacy_meta ) {
			if ( $has_legacy_meta ) {
				update_user_meta( $user_id, 'noptin_unsubscribed', 'yes' );
			}
			foreach ( array( 'unsubscribed', 'subscribed' ) as $status ) {
				update_noptin_subscriber_status( $id, $status );
				$this->assertSame( $status, noptin_get_subscriber( $id )->get_status() );
				$this->assertSame( $has_legacy_meta, metadata_exists( 'user', $user_id, 'noptin_unsubscribed' ) );
				$this->assertSame( $has_legacy_meta ? 'yes' : '', get_user_meta( $user_id, 'noptin_unsubscribed', true ) );
				$this->assertSame( 'unsubscribed' === $status, noptin_is_email_unsubscribed( $email ) );
			}
		}
		$this->assertFalse( has_action( 'noptin_subscriber_status_set_to_subscribed', 'sync_user_on_noptin_subscription_status_change' ) );
		$this->assertFalse( has_action( 'noptin_subscriber_status_set_to_unsubscribed', 'sync_user_on_noptin_subscription_status_change' ) );
		$this->assertNull( sync_user_on_noptin_subscription_status_change( noptin_get_subscriber( $id ) ) );
		$this->assertSame( 'yes', get_user_meta( $user_id, 'noptin_unsubscribed', true ) );
	}

	/** Eligibility reads ignore legacy flags without creating or changing subscriber records. */
	public function test_missing_subscribers_and_invalid_users() {
		$email = 'consent-no-record@example.test';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );
		update_user_meta( $user_id, 'noptin_unsubscribed', 'unsubscribed' );
		$this->assertFalse( noptin_is_email_unsubscribed( $email ) );
		$this->assertFalse( noptin_is_wp_user_unsubscribed( $user_id ) );
		$this->assertFalse( noptin_get_subscriber( $email )->exists() );
		$this->assertFalse( noptin_is_wp_user_unsubscribed( 0 ) );
		$this->assertFalse( noptin_is_wp_user_unsubscribed( PHP_INT_MAX ) );
		$this->assertFalse( noptin_is_email_unsubscribed( 'invalid email' ) );
		$this->assertSame( 'unsubscribed', get_user_meta( $user_id, 'noptin_unsubscribed', true ) );
	}

	/** Unsubscribing an unknown WordPress or guest address still records a real opt-out. */
	public function test_unknown_unsubscribe_creates_a_record() {
		$email = 'consent-new-optout@example.test';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );
		unsubscribe_noptin_subscriber( $email );
		$this->assertTrue( noptin_get_subscriber( $email )->exists() );
		$this->assertSame( 'unsubscribed', noptin_get_subscriber( $email )->get_status() );
		$this->assertTrue( noptin_is_email_unsubscribed( $email ) );
		$this->assertTrue( noptin_is_wp_user_unsubscribed( $user_id ) );
		$this->assertFalse( metadata_exists( 'user', $user_id, 'noptin_unsubscribed' ) );
		unsubscribe_noptin_subscriber( 'consent-guest@example.test' );
		$this->assertTrue( noptin_is_email_unsubscribed( 'consent-guest@example.test' ) );
	}

	/** The shared extension filter continues to apply to email and WordPress-user checks. */
	public function test_extension_suppression_is_preserved() {
		$email = 'consent-filter@example.test';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );
		add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
		add_filter( 'noptin_is_email_unsubscribed', '__return_true' );
		$this->assertTrue( noptin_is_email_unsubscribed( $email ) );
		$this->assertTrue( noptin_is_wp_user_unsubscribed( $user_id ) );
		remove_filter( 'noptin_is_email_unsubscribed', '__return_true' );
		$this->assertFalse( noptin_is_email_unsubscribed( $email ) );
		$this->assertFalse( noptin_is_wp_user_unsubscribed( $user_id ) );
	}

	/** Ordinary campaign preparation allows active records with stale meta and still rejects opt-outs. */
	public function test_campaign_sends_use_subscriber_consent() {
		$email = 'consent-send@example.test';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
		update_user_meta( $user_id, 'noptin_unsubscribed', 'unsubscribed' );
		Noptin_Test_Email_Sender::register();
		try {
			foreach ( array( array( 'subscriber' => $id ), array( 'user' => $user_id ) ) as $context ) {
				Noptin_Test_Email_Sender::reset();
				$campaign = new \Hizzle\Noptin\Emails\Email( 0 );
				$campaign->id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
				$campaign->subject = 'Consent regression';
				$campaign->options = array( 'email_type' => 'plain_text', 'content_plain_text' => 'This message is intercepted by the isolated test transport.' );
				$this->assertTrue( $campaign->send_to( array( 'email' => $email ) + $context, false ) );
				$this->assertContains( $email, (array) Noptin_Test_Email_Sender::$recipients );
				Noptin_Test_Email_Sender::reset();
				update_noptin_subscriber_status( $id, 'unsubscribed' );
				$this->assertWPError( $campaign->send_to( array( 'email' => $email ) + $context, false ) );
				$this->assertSame( array(), Noptin_Test_Email_Sender::$recipients );
				update_noptin_subscriber_status( $id, 'subscribed' );
			}
		} finally {
			Noptin_Test_Email_Sender::unregister();
			Noptin_Test_Email_Sender::reset();
		}
	}
}