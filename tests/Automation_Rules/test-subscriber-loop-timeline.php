<?php

namespace Hizzle\Noptin\Tests\Automation_Rules;

use Hizzle\Noptin\Tasks\Main as Tasks;
use Hizzle\Noptin\Tasks\Run_History;

require_once __DIR__ . '/includes/class-actions-test-case.php';

/** Real subscriber loops must be searchable without changing the trigger's execution subject. */
class Test_Subscriber_Loop_Timeline extends Actions_Test_Case {

	/** A non-root loop records each subscriber scope and links its summary to the main run. */
	public function test_subscriber_loop_timeline_preserves_task_and_execution_subjects() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$ids = array();
		foreach ( array( 'loop-one@example.test', 'loop-two@example.test' ) as $email ) {
			$ids[] = add_noptin_subscriber( array( 'email' => $email, 'status' => 'subscribed' ) );
			// Isolate automation summaries from creation activity, covered by lifecycle tests.
			noptin()->db()->delete_where( array( 'email' => $email, 'activity' => 'subscriber_activated' ), 'email_logs' );
		}
		$rule = $this->create_rule( 'test_spy_action' );
		$rule->set_workflow_name( 'Subscriber welcome workflow' );
		$rule->save();
		$loop = $this->create_rule( 'loop', array( 'loop_over' => 'subscribers', 'max_iterations' => 2 ), $rule->get_id() );
		$body = $this->create_rule( 'test_spy_action', array(), $loop->get_id() );
		$this->create_rule( 'test_spy_action', array(), $body->get_id() );
		$root = Tasks::create( array(
			'hook' => Run_History::HOOK, 'primary_id' => $rule->get_id(),
			'subject' => 'site-trigger@example.test', 'args' => array( 'subject' => 'site-trigger@example.test' ),
			'date_scheduled' => time() + HOUR_IN_SECONDS,
		) );
		$root->process();
		$this->drain_pending_automation_tasks();
		$iterations = Tasks::query( array( 'primary_id' => $body->get_id(), 'hook' => Run_History::HOOK, 'per_page' => 10 ) );
		$this->assertCount( 2, $iterations );
		foreach ( $iterations as $iteration ) {
			$args = json_decode( $iteration->get_args(), true );
			$id = (int) $args['provided_collections'][0]['item'];
			$this->assertContains( $id, $ids );
			$this->assertSame( 'site-trigger@example.test', $args['subject'] );
			$this->assertSame( 'site-trigger@example.test', $iteration->get_subject() );
			$rows = \Hizzle\Noptin\Subscribers\Records::activity_callback( array( 'id' => $id ) );
			$this->assertCount( 1, $rows );
			$this->assertSame( 'run:' . $root->get_id() . ':' . $iteration->get_id(), $rows[0]['id'] );
			$this->assertStringContainsString( '/runs/' . $rule->get_id() . '/' . $root->get_id(), rawurldecode( $rows[0]['action']['href'] ) );
		}
		foreach ( Test_Spy_Action::$runs as $run ) {
			$this->assertSame( 'site-trigger@example.test', $run['subject'] );
		}
		foreach ( Tasks::query( array( 'hook' => Run_History::HOOK, 'parent_id' => $root->get_id() ) ) as $step ) {
			$this->assertSame( 'site-trigger@example.test', $step->get_subject() );
		}
	}
}
