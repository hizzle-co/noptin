<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Admin\Support_Export;
use Hizzle\Noptin\Emails\Bulk\Main as Bulk;
use Hizzle\Noptin\Tasks\Main as Tasks;

/** Support exports preserve evidence while excluding credentials and email bodies. */
class Test_Support_Export extends Noptin_Regression_Test_Case {
	/** Set the required administrator context. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** Validate scope and deny users who cannot export sensitive diagnostics. */
	public function test_permissions_and_validation() {
		$export = new Support_Export();
		$this->assertWPError( $export->build( array() ) );
		$this->assertWPError( $export->build( array( 'emails' => 'broken-address' ) ) );
		$this->assertWPError( $export->build( array( 'campaigns' => array( '1 OR 1' ) ) ) );
		$this->assertWPError( $export->build( array( 'emails' => 'a@example.test', 'campaigns' => '1' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( Support_Export::can_export() );
		$this->assertWPError( $export->build( array( 'emails' => 'a@example.test' ) ) );
		$this->assertSame( array(), Support_Export::get_form_config() );
	}

	/** Exact address scoping includes unknown addresses, failures, metadata and task ancestry. */
	public function test_address_snapshot_and_nested_tasks() {
		$email = 'fiona_%@example.test';
		$id = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed', 'confirmed' => true, 'tags' => array( 'Club' ) ) );
		$this->assertIsInt( $id );
		$legacy_activity = array( array( 'time' => 1704067200, 'content' => 'Legacy activity evidence' ) );
		$subscriber = noptin_get_subscriber( $id );
		$subscriber->set_activity( $legacy_activity );
		$this->assertNotWPError( $subscriber->save() );
		update_noptin_subscriber_meta( $id, 'custom_support_value', 'retained' );
		update_noptin_subscriber_meta( $id, 'api_key', 'secret-meta' );
		$user = self::factory()->user->create( array( 'user_email' => $email ) );
		update_user_meta( $user, 'noptin_unsubscribed', 'yes' );
		$logs = '\Hizzle\Noptin\Emails\Logs\Main';
		$logs::create( 'send', 0, $email, 0 );
		$logs::create( 'send', 0, 'prefix' . $email, 1 );
		$parent = Tasks::create( array( 'hook' => 'support_parent', 'status' => 'manual', 'args' => array(), 'subject' => 'other@example.test' ) );
		$child = Tasks::create( array( 'hook' => 'support_child', 'status' => 'manual', 'args' => array( 'email' => $email, 'api_key' => 'secret-task', 'body' => 'EMAIL-BODY' ), 'history_parent_id' => $parent->get_id() ) );
		$loop = Tasks::create( array( 'hook' => 'support_loop', 'status' => 'manual', 'args' => array( 'provided_collections' => array( array( 'type' => 'subscribers', 'item' => $id ) ) ) ) );
		$other = Tasks::create( array( 'hook' => 'support_other', 'status' => 'manual', 'args' => array( 'email' => 'prefix' . $email ) ) );
		$report = ( new Support_Export() )->build( array( 'emails' => strtoupper( $email ) . ', missing@example.test,' . $email ) );
		$this->assertNotWPError( $report );
		$this->assertCount( 2, $report['addresses'] );
		$address = $report['addresses'][0];
		$this->assertSame( $email, $address['email'] );
		$this->assertArrayNotHasKey( 'activity', $address['subscribers'][0] );
		$this->assertSame( $legacy_activity, noptin_get_subscriber( $id )->get_activity() );
		$this->assertSame( 'retained', $address['subscribers'][0]['meta']['custom_support_value'][0] );
		$this->assertSame( '[redacted]', $address['subscribers'][0]['meta']['api_key'] );
		$this->assertSame( 'yes', $address['users'][0]['noptin_unsubscribed'] );
		$this->assertTrue( $address['users'][0]['unsubscribe_meta_exists'] );
		$this->assertFalse( $address['is_email_unsubscribed'] );
		$send_rows = array_values( array_filter( $address['email_logs'], static function ( $row ) { return 'send' === $row['activity']; } ) );
		$this->assertCount( 1, $send_rows );
		$this->assertSame( '0', (string) $send_rows[0]['activity_info'] );
		$ids = array_map( 'intval', array_column( $report['tasks'], 'id' ) );
		$this->assertContains( $parent->get_id(), $ids );
		$this->assertContains( $child->get_id(), $ids );
		$this->assertContains( $loop->get_id(), $ids );
		$this->assertNotContains( $other->get_id(), $ids );
		$json = wp_json_encode( $report );
		$this->assertStringNotContainsString( 'secret-task', $json );
		$this->assertStringNotContainsString( 'EMAIL-BODY', $json );
		$this->assertSame( array(), $report['addresses'][1]['subscribers'] );
		$this->assertSame( array(), $report['warnings'] );
	}

	/** Capture settings and last five tasks per sender hook without publishing an overdue campaign. */
	public function test_campaign_runtime_and_read_only_locks() {
		$id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft', 'post_content' => 'PRIVATE-CAMPAIGN-BODY' ) );
		update_post_meta( $id, 'campaign_type', 'newsletter' );
		$options = array( 'sender' => 'noptin', 'content_plain_text' => 'PRIVATE-PLAIN-BODY', 'noptin_subscriber_options' => array( 'tags' => array( 'Club' ) ), 'api_key' => 'secret-campaign' );
		update_post_meta( $id, 'campaign_data', (object) $options );
		// Use a direct stored future state so WP does not publish while creating the fixture.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future', 'post_date_gmt' => '2001-01-01 00:00:00' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		$expected = array();
		foreach ( array( Bulk::TASK_HOOK, Bulk::HEALTH_CHECK_HOOK ) as $hook ) {
			foreach ( range( 1, 7 ) as $index ) {
				$task = Tasks::create( array( 'hook' => $hook, 'status' => 'manual', 'args' => array( 'index' => $index ), 'metadata' => array( 'logs' => array( array( 'message' => 'Runner evidence' ) ) ) ) );
				$expected[ $hook ][] = $task->get_id();
			}
		}
		$lock = array( 'token' => 'secret-lock-token', 'expires' => time() - 60 );
		update_option( Bulk::LOCK_KEY, $lock );
		$report = ( new Support_Export() )->build( array( 'campaigns' => array( $id ) ) );
		$this->assertNotWPError( $report );
		$this->assertSame( 'future', get_post_status( $id ) );
		$this->assertEquals( (object) $options, get_post_meta( $id, 'campaign_data', true ) );
		$this->assertSame( $lock, get_option( Bulk::LOCK_KEY ) );
		$this->assertTrue( $report['runtime']['locks'][ Bulk::LOCK_KEY ]['expired'] );
		$this->assertTrue( $report['runtime']['locks'][ Bulk::LOCK_KEY ]['database_exists'] );
		$this->assertSame( 'noptin', $report['campaigns'][0]['options']['sender'] );
		$this->assertSame( array( 'Club' ), $report['campaigns'][0]['options']['noptin_subscriber_options']['tags'] );
		foreach ( $expected as $hook => $ids ) {
			$this->assertSame( array_slice( array_reverse( $ids ), 0, 5 ), array_map( 'intval', array_column( $report['runtime']['bulk_tasks'][ $hook ], 'id' ) ) );
			$this->assertSame( 'Runner evidence', $report['runtime']['bulk_tasks'][ $hook ][0]['metadata']['logs'][0]['message'] );
		}
		$this->assertArrayHasKey( 'automation_attention', $report['runtime'] );
		$json = wp_json_encode( $report );
		foreach ( array( 'PRIVATE-CAMPAIGN-BODY', 'PRIVATE-PLAIN-BODY', 'secret-campaign', 'secret-lock-token' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
		$this->assertSame( array(), $report['warnings'] );
	}

	/** Nested settings are redacted while useful log messages and identity subjects remain. */
	public function test_recursive_scrubbing() {
		$data = array( 'subject' => 'recipient@example.test', 'content_type' => 'html', 'metadata' => wp_json_encode( array( 'Authorization' => 'Bearer SECRET', 'logs' => array( array( 'message' => 'Skipped recipient' ) ) ) ), 'nested' => serialize( array( 'password' => 'SECRET', 'content_html' => 'BODY' ) ), 'url' => 'https://user:pass@example.test/path?token=SECRET&view=all' );
		$clean = Support_Export::scrub( $data );
		$this->assertSame( 'recipient@example.test', $clean['subject'] );
		$this->assertSame( 'html', $clean['content_type'] );
		$this->assertSame( 'Skipped recipient', $clean['metadata']['logs'][0]['message'] );
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( $clean ) );
		$this->assertStringNotContainsString( 'BODY', wp_json_encode( $clean ) );
	}
	/** Selected workflows include nested branches and tasks without an address filter. */
	public function test_complete_workflow_tree_and_selected_tasks() {
		global $wpdb;
		$table = noptin()->db()->get( 0, 'automation_rules' )->get_collection()->get_db_table_name();
		$ids = array();
		foreach ( array( 0, 0, 1 ) as $index => $parent_index ) {
			$parent_id = $index ? $ids[ $parent_index ] : 0;
			$this->assertNotFalse( $wpdb->insert( $table, array( 'action_id' => 'test_support_action', 'trigger_id' => 'test_support_trigger', 'action_settings' => wp_json_encode( array( 'tag' => 'Club', 'content_html' => 'PRIVATE-WORKFLOW-BODY' ) ), 'trigger_settings' => '{}', 'status' => 0, 'times_run' => 0, 'delay' => 60, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'workflow_name' => 'Support workflow', 'parent_id' => $parent_id, 'priority' => $index, 'metadata' => '{}' ) ) );
			$ids[] = (int) $wpdb->insert_id;
		}
		$task = Tasks::create( array( 'hook' => 'noptin_run_automation_rule', 'status' => 'manual', 'primary_id' => $ids[2], 'subject' => 'workflow-person@example.test', 'args' => array() ) );
		$report = ( new Support_Export() )->build( array( 'automation_rules' => array( $ids[0] ) ) );
		$this->assertSame( $ids, array_map( 'intval', array_column( $report['automation_rules'], 'id' ) ) );
		$this->assertContains( $task->get_id(), array_map( 'intval', array_column( $report['tasks'], 'id' ) ) );
		$this->assertSame( 'Club', $report['automation_rules'][0]['action_settings']['tag'] );
		$this->assertStringNotContainsString( 'PRIVATE-WORKFLOW-BODY', wp_json_encode( $report ) );
		$this->assertSame( array(), $report['runtime']['bulk_tasks'] );
		$this->assertSame( array(), $report['warnings'] );
	}

	/** Large log sections keep their newest entries and explicitly report truncation. */
	public function test_log_truncation_is_explicit() {
		global $wpdb;
		$table = noptin()->db()->get( 0, 'email_logs' )->get_collection()->get_db_table_name();
		$values = array_fill( 0, Support_Export::ROW_LIMIT + 1, "(0, 'large-export@example.test', 'send', '1', '2026-01-01 00:00:00')" );
		$this->assertNotFalse( $wpdb->query( "INSERT INTO `$table` (campaign_id, email, activity, activity_info, date_created) VALUES " . implode( ',', $values ) ) );
		$report = ( new Support_Export() )->build( array( 'emails' => 'large-export@example.test' ) );
		$this->assertCount( Support_Export::ROW_LIMIT, $report['addresses'][0]['email_logs'] );
		$this->assertContains( 'email_logs_large-export@example.test truncated at 10000 rows.', $report['warnings'] );
	}
}