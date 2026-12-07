<?php
/** Regression coverage for the task runner's database lock. */

use Hizzle\Noptin\Tasks\Main;

/** Exercise lock contention against the real WordPress options table. */
class Test_Task_Runner_Lock extends WP_UnitTestCase {
	private const OPTION = 'noptin_test_runner_process_lock';

	/** Create a runner isolated from the site's scheduled hooks. */
	private function runner() {
		return new class() extends Main {
			/** Use a fixture lock and skip hook registration. */
			public function __construct() {
				$this->cron_hook = 'noptin_test_runner';
			}

			/** Try to acquire the fixture lock. */
			public function acquire() {
				return $this->lock_process();
			}

			/** Release the fixture lock as this runner. */
			public function release() {
				$this->unlock_process();
			}
		};
	}

	/** Recover an empty option and leave status checks read-only. */
	public function test_acquire_recovers_empty_lock() {
		$runner = $this->runner();
		add_option( self::OPTION, '', '', true );
		$this->assertFalse( $runner->is_process_running() );
		$this->assertSame( '', get_option( self::OPTION ) );
		$this->assertTrue( $runner->acquire() );
		$this->assertFalse( $this->runner()->acquire() );
		$runner->release();
		$this->assertFalse( get_option( self::OPTION ) );
	}

	/** Preserve a competing lock inserted after the first runner reads a miss. */
	public function test_acquire_cannot_overwrite_competing_insert() {
		$this->check_competing_write( 'INSERT' );
	}

	/** Preserve a competing lock written after the first runner checks ownership. */
	public function test_release_cannot_delete_replacement() {
		$this->check_competing_write( 'DELETE' );
	}

	/**
	 * Interleave a database write immediately before acquisition or release.
	 *
	 * @param string $verb SQL verb to intercept.
	 */
	private function check_competing_write( $verb ) {
		global $wpdb;
		$runner      = $this->runner();
		$replacement = array( 'token' => 'other-runner', 'expires' => time() + 60 );
		if ( 'DELETE' === $verb ) {
			$this->assertTrue( $runner->acquire() );
		}

		$filter = static function ( $query ) use ( $wpdb, $verb, $replacement, &$filter ) {
			if ( 0 !== strpos( $query, $verb . ' ' ) || false === strpos( $query, self::OPTION ) ) {
				return $query;
			}

			remove_filter( 'query', $filter );
			$values = array( 'option_value' => maybe_serialize( $replacement ) );
			$key    = array( 'option_name' => self::OPTION );
			if ( 'INSERT' === $verb ) {
				$wpdb->insert( $wpdb->options, $key + $values + array( 'autoload' => 'no' ) );
			} else {
				$wpdb->update( $wpdb->options, $values, $key );
			}
			return $query;
		};

		add_filter( 'query', $filter );
		try {
			if ( 'INSERT' === $verb ) {
				$this->assertFalse( $runner->acquire() );
			}
			$runner->release();
			$this->assertSame( $replacement, get_option( self::OPTION ) );
			$this->assertTrue( $runner->is_process_running() );
		} finally {
			remove_filter( 'query', $filter );
			delete_option( self::OPTION );
		}
	}
}
