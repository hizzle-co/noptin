<?php
use Hizzle\Noptin\Dashboard\Main;

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** The first successful send switches onboarding to reports. */
class Test_Welcome_Campaigns extends Noptin_Regression_Test_Case {

	/** Create inert campaigns without invoking publishing or delivery hooks. */
	private function campaign( $status, $type = 'newsletter', $parent = 0 ) {
		global $wpdb;
		$id = self::factory()->post->create( array(
			'post_type' => 'noptin-campaign', 'post_status' => 'draft', 'post_parent' => $parent,
			'meta_input' => array( 'campaign_type' => $type, 'campaign_data' => array( 'subject' => 'Test' ) ),
		) );
		$wpdb->update( $wpdb->posts, array(
			'post_status' => $status, 'post_date_gmt' => '2035-03-15 10:00:00', 'post_date' => '2035-03-15 15:30:00',
		), array( 'ID' => $id ) );
		clean_post_cache( $id );
		return $id;
	}

	/** Unsent work stays visible, with site-local scheduling and no previews of child sends. */
	public function test_unsent_work() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'timezone_string', 'Asia/Kolkata' );
		update_option( 'time_format', 'H:i' );
		$this->assertTrue( Main::is_starter_site() );
		$draft = $this->campaign( 'draft' );
		$scheduled = $this->campaign( 'future' );
		$active = $this->campaign( 'publish', 'automation' );
		$child = $this->campaign( 'draft', 'newsletter', $active );
		$this->campaign( 'trash' );
		$this->campaign( 'draft', 'email_template' );
		$this->assertTrue( Main::is_starter_site() );
		$items = Main::get_welcome_campaigns();
		$this->assertSame( array( $draft, $scheduled, $active ), array_column( $items, 'id' ) );
		$this->assertSame( array( 'draft', 'future', 'active' ), array_column( $items, 'state' ) );
		$this->assertStringContainsString( '15:30', $items[1]['detail'] );
		$this->assertStringContainsString( 'noptin_campaign=' . $draft, $items[0]['edit_url'] );
		wp_set_current_user( 0 );
		$this->assertSame( array(), Main::get_welcome_campaigns() );
		update_post_meta( $child, '_noptin_sends', 1 );
		$this->assertFalse( Main::is_starter_site() );
	}

	/** Opening the dashboard is not a substitute for cron, even if the schedule has passed. */
	public function test_read_only_schedule() {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->campaign( 'future' );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => '2020-01-01 10:00:00' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		$items = Main::get_welcome_campaigns();
		$this->assertSame( $id, $items[0]['id'] );
		$this->assertSame( 'future', get_post_status( $id ) );
		$this->assertSame( 0, (int) get_post_meta( $id, '_noptin_sends', true ) );
	}

	/** Failed attempts do not count, but a successful log alone is enough. */
	public function test_delivery_history() {
		global $wpdb;
		$id = $this->campaign( 'draft' );
		update_post_meta( $id, '_noptin_sends', 0 );
		$entry = array( 'email' => 'test@example.org', 'campaign_id' => $id, 'date_created' => '2020-02-01 00:00:00', 'activity' => 'send', 'activity_info' => '0' );
		$wpdb->insert( $wpdb->prefix . 'noptin_email_logs', $entry );
		$this->assertTrue( Main::is_starter_site() );
		$entry['activity_info'] = '1';
		$wpdb->insert( $wpdb->prefix . 'noptin_email_logs', $entry );
		$this->assertFalse( Main::is_starter_site() );
	}

	/** Only editable published forms and active workflows belong in recent work. */
	public function test_setup_work() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sample = \Hizzle\Noptin\Forms\Main::get_default_form();
		$sample->save( 'publish' );
		$form = self::factory()->post->create( array( 'post_type' => 'noptin-form', 'post_title' => 'Sign up', 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_type' => 'noptin-form', 'post_status' => 'draft' ) );
		foreach ( array( true, false ) as $active ) {
			$rule = noptin_get_automation_rule( 0 );
			$rule->set_trigger_id( 'new_subscriber' );
			$rule->set_action_id( 'path' );
			$rule->set_workflow_name( $active ? 'New signups' : 'Off' );
			$rule->set_status( $active );
			$this->assertFalse( is_wp_error( $rule->save() ) );
		}
		$this->assertTrue( Main::is_starter_site() );
		$items = Main::get_recent_work();
		$this->assertCount( 2, $items );
		$by_state = array_column( $items, null, 'state' );
		$this->assertSame( $form, $by_state['form']['id'] );
		$this->assertSame( get_edit_post_link( $form, 'raw' ), $by_state['form']['edit_url'] );
		$this->assertSame( 'New signups', $by_state['workflow']['name'] );
		$this->assertStringContainsString( 'noptin-automation-rules', $by_state['workflow']['edit_url'] );
		wp_set_current_user( 0 );
		$this->assertSame( array(), Main::get_recent_work() );
	}
}
