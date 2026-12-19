<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Send attempts remain available while dashboard aggregates count only successes. */
class Test_Successful_Send_Reports extends Noptin_Regression_Test_Case {
	/** Failed attempts do not inflate the REST send total used by both engagement rates. */
	public function test_campaign_list_stats_exclude_failed_sends() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		update_post_meta( $id, 'campaign_type', 'newsletter' );
		update_post_meta( $id, '_noptin_sends', 20 );
		update_post_meta( $id, '_noptin_fails', 80 );
		update_post_meta( $id, '_noptin_opens', 10 );
		update_post_meta( $id, '_noptin_clicks', 5 );
		$email = new \Hizzle\Noptin\Emails\Email( $id );
		$this->assertSame( 20, $email->get_send_count() );
		$request = new WP_REST_Request( 'GET', '/wp/v2/noptin-campaign/' . $id );
		$request->set_query_params( array( 'context' => 'edit', '_fields' => 'id,noptin_list' ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$stats = $response->get_data()['noptin_list']['stats'];
		$this->assertSame( 20, $stats['send']['count'] );
		$this->assertSame( 10, $stats['open']['count'] );
		$this->assertSame( 5, $stats['click']['count'] );
		$this->assertEquals( 50, 100 * $stats['open']['count'] / $stats['send']['count'] );
		$this->assertEquals( 25, 100 * $stats['click']['count'] / $stats['send']['count'] );
		update_post_meta( $id, '_noptin_sends', 0 );
		$this->assertSame( 0, $email->get_send_count() );
		delete_post_meta( $id, '_noptin_sends' );
		$this->assertSame( 0, $email->get_send_count() );
	}

	/** Failed and unknown outcomes are not proof of delivery and must not block retries. */
	public function test_delivery_checks_exclude_failed_and_unknown_outcomes() {
		$campaign_id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		$logs = '\\Hizzle\\Noptin\\Emails\\Logs\\Main';
		$campaign = new \Hizzle\Noptin\Emails\Email( $campaign_id );
		$logs::create( 'send', $campaign_id, 'failed@example.test', 0 );
		$this->assertFalse( noptin_email_campaign_sent_to( $campaign_id, 'failed@example.test' ) );
		$this->assertTrue( $campaign->can_send_to( 'failed@example.test' ) );
		$logs::create( 'send', $campaign_id, 'failed@example.test', 1 );
		$this->assertTrue( noptin_email_campaign_sent_to( $campaign_id, 'failed@example.test' ) );
		$this->assertFalse( $campaign->can_send_to( 'failed@example.test' ) );
		$logs::create( 'send', $campaign_id, 'legacy@example.test' );
		$this->assertFalse( noptin_email_campaign_sent_to( $campaign_id, 'legacy@example.test' ) );
		$logs::create( 'send', $campaign_id, 'legacy@example.test', 0 );
		$this->assertFalse( noptin_email_campaign_sent_to( $campaign_id, 'legacy@example.test' ) );
		$this->assertFalse( $logs::did_activity( 'open', $campaign_id, 'legacy@example.test' ) );
	}

	/** Fresh checks see concurrent records without allowing a failed attempt to satisfy delivery. */
	public function test_fresh_delivery_check_bypasses_cached_result() {
		$logs = '\\Hizzle\\Noptin\\Emails\\Logs\\Main';
		$this->assertFalse( $logs::did_activity( 'send', 123, 'fresh@example.test' ) );
		$log = $logs::get( 0 );
		$log->set_props( array( 'activity' => 'send', 'campaign_id' => 123, 'email' => 'fresh@example.test', 'activity_info' => '0' ) );
		$log->save();
		$this->assertFalse( $logs::did_activity( 'send', 123, 'fresh@example.test', 'any', true ) );
		$log->set( 'activity_info', '1' );
		$log->save();
		$this->assertFalse( $logs::did_activity( 'send', 123, 'fresh@example.test' ) );
		$this->assertTrue( $logs::did_activity( 'send', 123, 'fresh@example.test', 'any', true ) );
	}

	/** Failed and unknown outcomes must not consume delivery quotas or determine release time. */
	public function test_rolling_delivery_limit_excludes_explicit_failures() {
		$logs = '\\Hizzle\\Noptin\\Emails\\Logs\\Main';
		$now = time();
		foreach ( array( array( '0', $now - 900 ), array( null, $now - 600 ), array( '1', $now - 300 ) ) as $event ) {
			$log = $logs::get( 0 );
			$log->set_props( array( 'activity' => 'send', 'campaign_id' => 123, 'email' => 'quota@example.test', 'activity_info' => $event[0], 'date_created' => $event[1] ) );
			$log->save();
		}
		$this->assertSame( 1, noptin_emails_sent_this_period() );
		$this->assertSame( $now - 300 + noptin_get_email_sending_rolling_period(), noptin_get_next_email_send_time() );
	}

	/** Failed attempts remain in activity but do not become delivered campaigns or engagement sends. */
	public function test_subscriber_delivery_views_exclude_failed_attempts() {
		$logs = '\\Hizzle\\Noptin\\Emails\\Logs\\Main';
		$campaign_id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		$id = add_noptin_subscriber( array( 'email' => 'metrics@example.test', 'status' => 'subscribed' ) );
		$logs::create( 'send', $campaign_id, 'metrics@example.test', 0 );
		$this->assertSame( array(), \Hizzle\Noptin\Subscribers\Records::emails_callback( array( 'id' => $id ) ) );
		\Hizzle\Noptin\Subscribers\Main::recalculate_subscriber_engagement_rate( $id );
		$this->assertSame( 0, (int) noptin_get_subscriber( $id )->get( 'total_emails_sent' ) );
		$logs::create( 'send', $campaign_id, 'metrics@example.test', 1 );
		\Hizzle\Noptin\Subscribers\Main::recalculate_subscriber_engagement_rate( $id );
		$this->assertSame( 1, (int) noptin_get_subscriber( $id )->get( 'total_emails_sent' ) );
		$rows = \Hizzle\Noptin\Subscribers\Records::emails_callback( array( 'id' => $id ) );
		$this->assertCount( 1, $rows );
		$this->assertCount( 1, $rows[0]['time'] );
	}

	/** Check persisted outcomes and REST aggregation without sending external email. */
	public function test_attempts_and_successful_report_totals() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$campaign_id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		$logs = '\Hizzle\Noptin\Emails\Logs\Main';
		$failed = $logs::create( 'send', $campaign_id, 'retry@example.test', 0 );
		$this->assertFalse( is_wp_error( $failed ) );
		$this->assertSame( '0', (string) $logs::get( $failed )->get( 'activity_info' ) );
		$logs::create( 'send', $campaign_id, 'retry@example.test', 1 );
		$logs::create( 'send', $campaign_id, 'failed@example.test', 0 );
		$logs::create( 'send', $campaign_id, 'legacy@example.test' );
		$logs::create( 'open', $campaign_id, 'retry@example.test' );
		$logs::create( 'click', $campaign_id, 'retry@example.test', 'https://example.test/' );
		$logs::create( 'unsubscribe', $campaign_id, 'retry@example.test' );
		$this->assertSame( 4, (int) $logs::query( array( 'campaign_id' => $campaign_id, 'activity' => 'send' ), 'count' ) );

		$params = array(
            'campaign_id' => $campaign_id,
            'aggregate' => array( 'email' => array( array( 'function' => 'COUNT', 'distinct' => true, 'as' => 'count_unique' ) ) ),
            'groupby' => array( 'activity' => 'activity', 'campaign_id' => 'campaign_id' ),
        );
        $rows = array();
        foreach ( array( array( 'activity' => 'send', 'activity_info' => '1' ), array( 'activity_not' => 'send' ) ) as $filters ) {
            $request = new WP_REST_Request( 'GET', '/noptin/v1/email_logs/aggregate' );
            $request->set_query_params( array_merge( $params, $filters ) );
            $response = rest_get_server()->dispatch( $request );
            $this->assertSame( 200, $response->get_status() );
            $rows = array_merge( $rows, $response->get_data() );
        }
        $totals = array_column( $rows, 'count_unique', 'activity' );
        foreach ( array( 'send', 'open', 'click', 'unsubscribe' ) as $activity ) {
            $this->assertSame( 1, (int) $totals[ $activity ], $activity );
        }
    }

    /** @var bool Whether the isolated transport should throw a failure. */
    private $transport_failure = true;

    /** Replace the real mail transport with an isolated test method. */
    public function sending_function() {
        return array( $this, 'send_result' );
    }

    /** Simulate success or a transport exception without sending email. */
    public function send_result() {
        if ( $this->transport_failure ) {
            throw new RuntimeException( 'Simulated SMTP transport error.' );
        }
        return true;
    }

    /** Persist transport errors per recipient while leaving successful metadata empty. */
    public function test_sender_persists_error_metadata() {
        $parent_id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
        $campaign_id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft', 'post_parent' => $parent_id ) );
        add_filter( 'noptin_email_sending_function', array( $this, 'sending_function' ) );
        foreach ( array( true, false ) as $failure ) {
            $this->transport_failure = $failure;
            $result = \Hizzle\Noptin\Emails\Sender::send( array(
                'recipients' => array( 'one@example.test', 'two@example.test' ),
                'subject' => 'Transport outcome regression',
                'message' => 'No external email is sent.',
                'campaign_id' => $campaign_id,
            ) );
            $this->assertSame( ! $failure, $result );
            $this->assertSame( $failure ? 0 : 2, (int) get_post_meta( $campaign_id, '_noptin_sends', true ) );
            $this->assertSame( $failure ? 0 : 2, (int) get_post_meta( $parent_id, '_noptin_sends', true ) );
        }
        $logs = \Hizzle\Noptin\Emails\Logs\Main::query( array( 'campaign_id' => $campaign_id, 'activity' => 'send' ) );
        $this->assertCount( 4, $logs );
        foreach ( $logs as $log ) {
            if ( '0' === (string) $log->get( 'activity_info' ) ) {
                $this->assertSame( 'Simulated SMTP transport error.', $log->get_meta( 'error' ) );
            } else {
                $this->assertSame( '1', (string) $log->get( 'activity_info' ) );
                $this->assertArrayNotHasKey( 'error', $log->get_metadata() );
            }
        }
    }

    /** Preparation failures produce a skipped event without a transport attempt or legacy activity write. */
    public function test_preparation_failure_logs_skipped_send() {
        $campaign_id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
        $subscriber_id = add_noptin_subscriber( array( 'email' => 'unsubscribed@example.test', 'status' => 'unsubscribed' ) );
        $this->assertTrue( is_numeric( $subscriber_id ) );
        $before = noptin_get_subscriber( $subscriber_id )->get_activity();
        $campaign = new \Hizzle\Noptin\Emails\Email( $campaign_id );
        $result = $campaign->send_to( 'unsubscribed@example.test', false );
        $this->assertWPError( $result );
        $logs = \Hizzle\Noptin\Emails\Logs\Main::query( array( 'campaign_id' => $campaign_id ) );
        $this->assertCount( 1, $logs );
        $log = reset( $logs );
        $this->assertSame( 'send_skipped', $log->get( 'activity' ) );
        $this->assertSame( 'unsubscribed@example.test', $log->get( 'email' ) );
        $this->assertSame( $result->get_error_message(), $log->get_meta( 'error' ) );
        $this->assertSame( $result->get_error_code(), $log->get_meta( 'error_code' ) );
        $this->assertSame( 'preparation', $log->get_meta( 'stage' ) );
        $this->assertSame( $before, noptin_get_subscriber( $subscriber_id )->get_activity() );
        $this->assertSame( 0, (int) \Hizzle\Noptin\Emails\Logs\Main::query( array( 'campaign_id' => $campaign_id, 'activity' => 'send' ), 'count' ) );
    }
}
