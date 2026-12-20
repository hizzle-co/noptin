<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Onboarding\Installer;
use Hizzle\Noptin\Tasks\Main as Tasks;

/** Upgrade scheduling and per-subscriber migration tasks use disposable databases only. */
class Test_Subscriber_Activity_Migration_Tasks extends Noptin_Regression_Test_Case {
	const SCHEDULE = 'noptin_schedule_migrate_subscriber_activity';
	const MIGRATE  = 'noptin_migrate_subscriber_activity';

	/** Isolate whole-collection scheduling from the subscriber seeded during WordPress installation. */
	public function set_up() {
		parent::set_up();
		remove_all_actions( 'noptin_tasks_ensure_cron_scheduled' );
		global $wpdb;
		$table = noptin_get_subscriber( 0 )->get_collection()->get_db_table_name();
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ) );
		// Whole-collection assertions need matching empty log and scheduler inventories.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}noptin_email_logs WHERE activity IN ('subscriber_activated', 'subscriber_deactivated')" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}noptin_tasks WHERE hook IN ('noptin_schedule_migrate_subscriber_activity', 'noptin_migrate_subscriber_activity', 'noptin_recalculate_subscriber_engagement_rate')" );
	}

	/**
	 * Create historical subscriber data without the live initial-activation row.
	 *
	 * @param array $activity Legacy activity entries.
	 * @param string $status Initial status.
	 * @return \Hizzle\Noptin\Subscribers\Subscriber Fixture subscriber.
	 */
	private function subscriber( $activity = array(), $status = 'subscribed' ) {
		$id = add_noptin_subscriber( array( 'email' => wp_generate_uuid4() . '@example.test', 'status' => $status ) );
		$this->assertTrue( is_numeric( $id ) );
		$subscriber = noptin_get_subscriber( $id );
		global $wpdb;
		// Datastore delete_where() truncates empty tables and commits the test transaction.
		$wpdb->delete( $wpdb->prefix . 'noptin_email_logs', array( 'email' => $subscriber->get_email(), 'activity' => 'subscriber_activated' ) );
		$subscriber->set( 'date_created', 1704067200 );
		$subscriber->set_activity( $activity );
		$this->assertFalse( is_wp_error( $subscriber->save() ) );
		return $subscriber;
	}

	/** Invoke the private upgrade routine only in this disposable database. */
	private function enqueue() {
		$method = new ReflectionMethod( Installer::class, 'upgrade_from_7' );
		$method->setAccessible( true );
		$method->invoke( null );
	}

	/**
	 * Fetch tasks for one of the two migration hooks in ID order.
	 *
	 * @param string $hook Task hook.
	 * @return array Persisted tasks.
	 */
	private function tasks( $hook = self::MIGRATE ) {
		return Tasks::query( array( 'hook' => $hook, 'per_page' => 500, 'orderby' => 'id', 'order' => 'ASC' ) );
	}

	/**
	 * Count lifecycle rows for one fixture or the whole isolated test collection.
	 *
	 * @param object|null $subscriber Optional subscriber.
	 * @return int Lifecycle row count.
	 */
	private function logs( $subscriber = null ) {
		$args = array( 'activity' => array( 'subscriber_activated', 'subscriber_deactivated' ) );
		if ( $subscriber ) {
			$args['email'] = $subscriber->get_email();
		}
		return (int) \Hizzle\Noptin\Emails\Logs\Main::query( $args, 'count' );
	}

	/** The installer must schedule before the subscriber datastore is initialized. */
	public function test_upgrade_defers_tasks_until_datastore_initialization() {
		$this->subscriber();
		global $wpdb;
		$hook = 'noptin_db_init';
		$previous_count = $GLOBALS['wp_actions'][ $hook ] ?? null;
		$previous_hook = $GLOBALS['wp_filter'][ $hook ] ?? null;
		try {
			unset( $GLOBALS['wp_actions'][ $hook ] );
			// Isolate the deferred task callback from the site's other database-init callbacks.
			$GLOBALS['wp_filter'][ $hook ] = new WP_Hook();
			$this->enqueue();
			$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE hook = %s', $wpdb->prefix . 'noptin_tasks', self::SCHEDULE
			) ) );
			do_action( $hook );
			$this->assertCount( 1, $this->tasks( self::SCHEDULE ) );
			$this->assertSame( array(), $this->tasks() );
		} finally {
			if ( null === $previous_count ) {
				unset( $GLOBALS['wp_actions'][ $hook ] );
			} else {
				$GLOBALS['wp_actions'][ $hook ] = $previous_count;
			}
			if ( null === $previous_hook ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
			} else {
				$GLOBALS['wp_filter'][ $hook ] = $previous_hook;
			}
		}
	}
	/** Version eight schedules activity migration once when upgrading an installed version seven. */
	public function test_database_version_gate() {
		$this->subscriber();
		$this->assertSame( 8, noptin()->db_version );
		update_option( 'noptin_db_version', 7 );
		Installer::maybe_upgrade_db();
		$this->assertCount( 1, $this->tasks( self::SCHEDULE ) );
		$this->assertSame( array(), $this->tasks() );
		$this->assertSame( 8, (int) get_option( 'noptin_db_version' ) );
		Installer::maybe_upgrade_db();
		$this->assertCount( 1, $this->tasks( self::SCHEDULE ) );
		$this->assertSame( 0, $this->logs() );
	}
	/** All scheduler offsets are queued up front, five minutes apart, and page independently. */
	public function test_staggered_pages_schedule_one_task_per_subscriber() {
		$ids = array();
		for ( $i = 0; $i < 201; ++$i ) {
			$ids[] = $this->subscriber( array(), 'pending' )->get_id();
		}
		$this->enqueue();
		$pages = $this->tasks( self::SCHEDULE );
		$this->assertCount( 3, $pages );
		$this->assertSame( array(), $this->tasks() );
		foreach ( $pages as $index => $page ) {
			$this->assertSame( array( $index * 100 ), json_decode( $page->get_args(), true ) );
			$this->assertSame( 'pending', $page->get_status() );
			if ( $index ) {
				$this->assertSame( 5 * MINUTE_IN_SECONDS, $page->get_date_scheduled()->getTimestamp() - $pages[ $index - 1 ]->get_date_scheduled()->getTimestamp() );
			}
		}
		// Pages need not execute in offset order and do not schedule more pages themselves.
		$pages[1]->process();
		$jobs = $this->tasks();
		$this->assertCount( 100, $jobs );
		foreach ( $jobs as $index => $job ) {
			$this->assertSame( $ids[ 100 + $index ], (int) json_decode( $job->get_args(), true )[0] );
			$this->assertSame( noptin_get_subscriber( $ids[ 100 + $index ] )->get_email(), $job->get_lookup_key() );
		}
		$pages[0]->process();
		$pages[2]->process();
		$jobs = $this->tasks();
		$this->assertCount( 201, $jobs );
		$scheduled_ids = array_map( static function ( $job ) { return (int) json_decode( $job->get_args(), true )[0]; }, $jobs );
		sort( $scheduled_ids );
		$this->assertSame( $ids, $scheduled_ids );
		$this->assertCount( 3, $this->tasks( self::SCHEDULE ) );
		$this->assertSame( 0, $this->logs() );
	}

	/** An empty subscriber collection queues no scheduler or worker tasks. */
	public function test_empty_collection() {
		$this->enqueue();
		$this->assertSame( array(), $this->tasks( self::SCHEDULE ) );
		$this->assertSame( array(), $this->tasks() );
	}

	/** A partially written subscriber can be retried without blocking other subscribers. */
	public function test_independent_tasks_and_partial_write_retry() {
		$activity = array( array( 'time' => 1704240000, 'content' => 'Unsubscribed from the newsletter' ) );
		$first = $this->subscriber( $activity );
		$second = $this->subscriber();
		$this->enqueue();
		$this->tasks( self::SCHEDULE )[0]->process();
		$jobs = $this->tasks();
		$this->assertCount( 2, $jobs );
		$failure = function ( $log ) {
			if ( 'subscriber_deactivated' === $log->get( 'activity' ) ) {
				throw new \Hizzle\Store\Store_Exception( 'migration_insert_failed', 'Isolated migration insert failure.' );
			}
		};
		add_action( 'noptin_email_log_before_create', $failure );
		$jobs[0]->process();
		$jobs[1]->process();
		remove_action( 'noptin_email_log_before_create', $failure );
		$this->assertSame( 'failed', Tasks::get( $jobs[0]->get_id() )->get_status() );
		$this->assertSame( 'complete', Tasks::get( $jobs[1]->get_id() )->get_status() );
		$this->assertSame( 1, $this->logs( $first ) );
		$this->assertSame( 1, $this->logs( $second ) );
		$retry = Tasks::retry_task( Tasks::get( $jobs[0]->get_id() ) );
		$retry->process();
		$this->assertSame( 'complete', Tasks::get( $retry->get_id() )->get_status() );
		$this->assertSame( 2, $this->logs( $first ) );
		$this->assertSame( $activity, noptin_get_subscriber( $first->get_id() )->get_activity() );
	}

	/** Failed subscriber reads remain retryable rather than being silently skipped. */
	public function test_read_failure_and_retry() {
		$subscriber = $this->subscriber();
		$this->enqueue();
		$this->tasks( self::SCHEDULE )[0]->process();
		$job = $this->tasks()[0];
		$failure = function () {
			throw new \Hizzle\Store\Store_Exception( 'migration_read_failed', 'Isolated subscriber read failure.' );
		};
		add_action( 'noptin_subscriber_before_read', $failure );
		$job->process();
		remove_action( 'noptin_subscriber_before_read', $failure );
		$this->assertSame( 'failed', Tasks::get( $job->get_id() )->get_status() );
		$this->assertSame( 0, $this->logs( $subscriber ) );
		$retry = Tasks::retry_task( Tasks::get( $job->get_id() ) );
		$retry->process();
		$this->assertSame( 1, $this->logs( $subscriber ) );
	}

	/** A subscriber deleted after scheduling needs no migration and does not fail its task. */
	public function test_deleted_subscriber() {
		$subscriber = $this->subscriber();
		$this->enqueue();
		$this->tasks( self::SCHEDULE )[0]->process();
		$job = $this->tasks()[0];
		$subscriber->delete();
		$job->process();
		$this->assertSame( 'complete', Tasks::get( $job->get_id() )->get_status() );
		$this->assertSame( 0, $this->logs() );
	}

	/** Repeated scheduler and subscriber execution reuses previously migrated log rows. */
	public function test_repeated_runs_do_not_duplicate_logs() {
		$subscriber = $this->subscriber();
		$this->enqueue();
		$this->tasks( self::SCHEDULE )[0]->process();
		$this->tasks()[0]->process();
		do_action( self::SCHEDULE, 0 );
		$jobs = $this->tasks();
		$this->assertCount( 2, $jobs );
		$jobs[1]->process();
		do_action( self::MIGRATE, $subscriber->get_id() );
		$this->assertSame( 1, $this->logs( $subscriber ) );
	}

	/** Scheduler failure is visible and retry safely handles any already-created subscriber jobs. */
	public function test_scheduler_failure_and_retry() {
		$first = $this->subscriber();
		$second = $this->subscriber();
		$this->enqueue();
		$page = $this->tasks( self::SCHEDULE )[0];
		$failure = function ( $task ) use ( $second ) {
			$args = json_decode( $task->get_args(), true );
			if ( self::MIGRATE === $task->get_hook() && (int) $args[0] === $second->get_id() ) {
				throw new \Hizzle\Store\Store_Exception( 'migration_schedule_failed', 'Isolated worker scheduling failure.' );
			}
		};
		add_action( 'noptin_task_before_create', $failure );
		$page->process();
		remove_action( 'noptin_task_before_create', $failure );
		$this->assertSame( 'failed', Tasks::get( $page->get_id() )->get_status() );
		$this->assertCount( 1, $this->tasks() );
		$retry = Tasks::retry_task( Tasks::get( $page->get_id() ) );
		$retry->process();
		$this->assertSame( 'complete', Tasks::get( $retry->get_id() )->get_status() );
		foreach ( $this->tasks() as $job ) {
			$job->process();
		}
		$this->assertSame( 1, $this->logs( $first ) );
		$this->assertSame( 1, $this->logs( $second ) );
	}

	/** A fresh install does not backfill subscribers or enqueue historical migration work. */
	public function test_fresh_install_does_not_schedule_historical_migration() {
		$this->subscriber();
		$method = new ReflectionMethod( Installer::class, 'upgrade' );
		$method->setAccessible( true );
		$method->invoke( null, 0, 8 );
		$this->assertSame( array(), $this->tasks( self::SCHEDULE ) );
		$this->assertSame( array(), $this->tasks() );
		$this->assertSame( 8, (int) get_option( 'noptin_db_version' ) );
	}

	/** An exact full page needs no extra empty scheduler task. */
	public function test_exact_hundred_subscribers_do_not_create_an_extra_page() {
		for ( $i = 0; $i < 100; ++$i ) {
			$this->subscriber( array(), 'pending' );
		}
		$this->enqueue();
		$pages = $this->tasks( self::SCHEDULE );
		$this->assertCount( 1, $pages );
		$this->assertSame( array( 0 ), json_decode( $pages[0]->get_args(), true ) );
		$pages[0]->process();
		$this->assertCount( 100, $this->tasks() );
		do_action( self::SCHEDULE, 100 );
		$this->assertCount( 100, $this->tasks() );
		$this->assertCount( 1, $this->tasks( self::SCHEDULE ) );
	}

	/** A failed scheduler SELECT cannot look like an empty successful page and is retryable. */
	public function test_scheduler_database_query_failure_is_retryable() {
		global $wpdb;
		$subscriber = $this->subscriber();
		$this->enqueue();
		$page = $this->tasks( self::SCHEDULE )[0];
		$matched = false;
		$table = $wpdb->prefix . 'noptin_subscribers';
		$failure = static function ( $query ) use ( &$matched, $table ) {
			if ( 0 === strpos( $query, 'SELECT id, email FROM' ) && false !== strpos( $query, $table ) ) {
				$matched = true;
				return 'SELECT noptin_test_missing_column FROM `' . $table . '`';
			}
			return $query;
		};
		$previous_suppression = $wpdb->suppress_errors( true );
		add_filter( 'query', $failure );
		try {
			$page->process();
		} finally {
			remove_filter( 'query', $failure );
			$wpdb->suppress_errors( $previous_suppression );
		}
		$this->assertTrue( $matched );
		$this->assertSame( 'failed', Tasks::get( $page->get_id() )->get_status() );
		$this->assertSame( array(), $this->tasks() );
		$retry = Tasks::retry_task( Tasks::get( $page->get_id() ) );
		$retry->process();
		$this->assertSame( 'complete', Tasks::get( $retry->get_id() )->get_status() );
		$jobs = $this->tasks();
		$this->assertCount( 1, $jobs );
		$jobs[0]->process();
		$this->assertSame( 1, $this->logs( $subscriber ) );
	}
	/** Older engagement upgrades chain into version eight without running activity migration at seven. */
	public function test_upgrade_from_six_chains_without_enabling_migration_early() {
		$this->subscriber();
		$method = new ReflectionMethod( Installer::class, 'upgrade' );
		$method->setAccessible( true );
		$version = noptin()->db_version;
		try {
			// Exercise the old target in memory; the released plugin remains at version eight.
			noptin()->db_version = 7;
			$method->invoke( null, 6, 7 );
			$this->assertCount( 1, $this->tasks( 'noptin_recalculate_subscriber_engagement_rate' ) );
			$this->assertSame( array(), $this->tasks( self::SCHEDULE ) );
			noptin()->db_version = 8;
			$method->invoke( null, 6, 8 );
			$this->assertCount( 1, $this->tasks( self::SCHEDULE ) );
			$this->assertSame( array(), $this->tasks() );
		} finally {
			noptin()->db_version = $version;
		}
		$this->assertSame( 8, noptin()->db_version );
	}
}