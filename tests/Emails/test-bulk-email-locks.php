<?php
/** Regression coverage for corrupt bulk sender locks in real WordPress options. */

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Emails\Bulk\Main;

/** Verify recovery without losing mutual exclusion or racing replacement locks. */
class Test_Bulk_Email_Locks extends Noptin_Regression_Test_Case {

	/** Start each test without a sender lease. */
	public function set_up() {
		parent::set_up();
		Main::release_lock();
		delete_option( Main::LOCK_KEY );
	}

	/** Restore the option and cache state for the surrounding suite. */
	public function tear_down() {
		Main::release_lock();
		delete_option( Main::LOCK_KEY );
		parent::tear_down();
	}

	/**
	 * Recover invalid options, including autoloaded options cached before cleanup.
	 *
	 * @dataProvider invalid_locks
	 * @param mixed $value Invalid stored value.
	 */
	public function test_invalid_lock_is_replaced( $value ) {
		foreach ( array( false, true ) as $autoload ) {
			Main::release_lock();
			$this->assertTrue( add_option( Main::LOCK_KEY, $value, '', $autoload ) );
			get_option( Main::LOCK_KEY );
			wp_load_alloptions();

			$this->assertTrue( Main::acquire_lock(), 'Invalid existing options must not block sending.' );
			$this->assertTrue( Main::is_process_running() );
			$this->assertFalse( Main::acquire_lock(), 'Recovery must still exclude a second sender.' );
		}
	}

	/**
	 * Inspecting recovery must clear an invalid lock without acquiring a new one.
	 *
	 * @dataProvider invalid_locks
	 * @param mixed $value Invalid stored value.
	 */
	public function test_recovery_check_clears_invalid_lock( $value ) {
		add_option( Main::LOCK_KEY, $value, '', true );
		$this->assertFalse( Main::is_process_running() );
		$this->assertFalse( get_option( Main::LOCK_KEY ) );
	}

	/** Invalid values that previously blocked sending or caused arithmetic warnings. */
	public function invalid_locks() {
		return array(
			'empty string'   => array( '' ),
			'zero string'    => array( '0' ),
			'zero integer'   => array( 0 ),
			'false'          => array( false ),
			'null'           => array( null ),
			'negative'       => array( -1 ),
			'text'           => array( 'invalid' ),
			'array'          => array( array( 'unexpected' => 'value' ) ),
			'legacy timestamp' => array( time() ),
			'expired array'  => array( array( 'token' => 'expired', 'expires' => time() - 10 ) ),
			'future array'   => array( array( 'token' => 'future', 'expires' => time() + HOUR_IN_SECONDS ) ),
			'missing token'  => array( array( 'expires' => time() + Main::LOCK_TTL ) ),
			'invalid token'  => array( array( 'token' => array(), 'expires' => time() + Main::LOCK_TTL ) ),
			'missing expiry' => array( array( 'token' => 'missing' ) ),
			'null expiry'    => array( array( 'token' => 'null', 'expires' => null ) ),
			'invalid expiry' => array( array( 'token' => 'invalid', 'expires' => 'tomorrow' ) ),
			'expired'        => array( time() - Main::LOCK_TTL - 10 ),
			'future'         => array( time() + HOUR_IN_SECONDS ),
			'overflow'       => array( str_repeat( '9', 100 ) ),
		);
	}

	/** Live array locks exclude another sender and remain unchanged during checks. */
	public function test_live_lock_excludes_another_sender() {
		$this->assertTrue( Main::acquire_lock() );
		$lock = get_option( Main::LOCK_KEY );
		$this->assertIsArray( $lock );
		$this->assertNotEmpty( $lock['token'] );
		$this->assertIsInt( $lock['expires'] );
		$this->assertTrue( Main::is_process_running() );
		$this->assertFalse( Main::acquire_lock() );
		$this->assertSame( $lock, get_option( Main::LOCK_KEY ) );
		Main::release_lock();
		$this->assertFalse( Main::is_process_running() );
		$this->assertTrue( Main::acquire_lock() );
		$this->assertNotSame( $lock['token'], get_option( Main::LOCK_KEY )['token'] );
	}

	/** A process that never acquired the current lock must not release it. */
	public function test_release_without_ownership_preserves_lock() {
		$lock = array( 'token' => wp_generate_uuid4(), 'expires' => time() + Main::LOCK_TTL );
		add_option( Main::LOCK_KEY, $lock, '', false );
		Main::release_lock();
		$this->assertSame( $lock, get_option( Main::LOCK_KEY ) );
	}

	/** Two requests that both observed no lock must not overwrite each other's lease. */
	public function test_acquisition_preserves_a_concurrent_insert() {
		global $wpdb;
		$replacement = array( 'token' => wp_generate_uuid4(), 'expires' => time() + Main::LOCK_TTL );
		$insert = static function ( $query ) use ( $wpdb, $replacement, &$insert ) {
			if ( 0 === strpos( $query, 'INSERT INTO' ) && false !== strpos( $query, Main::LOCK_KEY ) ) {
				remove_filter( 'query', $insert );
				// A separate request can insert after the current request cached a miss.
				$wpdb->insert( $wpdb->options, array( 'option_name' => Main::LOCK_KEY, 'option_value' => maybe_serialize( $replacement ), 'autoload' => 'no' ) );
			}
			return $query;
		};
		add_filter( 'query', $insert );
		try {
			$this->assertFalse( Main::acquire_lock() );
			wp_cache_delete( Main::LOCK_KEY, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$this->assertSame( $replacement, get_option( Main::LOCK_KEY ) );
			Main::release_lock();
			$this->assertSame( $replacement, get_option( Main::LOCK_KEY ) );
		} finally {
			remove_filter( 'query', $insert );
		}
	}

	/** A sender finishing after its lease was replaced cannot release the new lease. */
	public function test_old_owner_cannot_release_a_replacement_lock() {
		$this->assertTrue( Main::acquire_lock() );
		$replacement = array( 'token' => wp_generate_uuid4(), 'expires' => time() + Main::LOCK_TTL );
		update_option( Main::LOCK_KEY, $replacement );
		Main::release_lock();
		$this->assertSame( $replacement, get_option( Main::LOCK_KEY ) );
		$this->assertFalse( Main::acquire_lock() );
		Main::release_lock();
		$this->assertSame( $replacement, get_option( Main::LOCK_KEY ) );
	}

	/** Reproduce a second sender replacing an invalid lock during conditional cleanup. */
	public function test_cleanup_preserves_a_concurrent_replacement() {
		add_option( Main::LOCK_KEY, '', '', false );
		$replacement = array( 'token' => wp_generate_uuid4(), 'expires' => time() + Main::LOCK_TTL );
		$replace = $this->replace_lock_during_delete( $replacement );
		try {
			$this->assertFalse( Main::acquire_lock() );
			$this->assertSame( $replacement, get_option( Main::LOCK_KEY ) );
			$this->assertTrue( Main::is_process_running() );
		} finally {
			remove_filter( 'query', $replace );
		}
	}

	/** Ownership checks and deletion must also tolerate replacement between queries. */
	public function test_release_preserves_replacement_during_delete() {
		$this->assertTrue( Main::acquire_lock() );
		$replacement = array( 'token' => wp_generate_uuid4(), 'expires' => time() + Main::LOCK_TTL );
		$replace = $this->replace_lock_during_delete( $replacement );
		try {
			Main::release_lock();
			$this->assertSame( $replacement, get_option( Main::LOCK_KEY ) );
			$this->assertTrue( Main::is_process_running() );
		} finally {
			remove_filter( 'query', $replace );
		}
	}

	/**
	 * Simulate a second request writing its lock immediately before deletion.
	 *
	 * @param array $replacement New sender's lock.
	 * @return Closure Query filter to remove after the assertion.
	 */
	private function replace_lock_during_delete( $replacement ) {
		global $wpdb;
		$replace = static function ( $query ) use ( $wpdb, $replacement, &$replace ) {
			if ( 0 === strpos( $query, 'DELETE FROM' ) && false !== strpos( $query, Main::LOCK_KEY ) ) {
				remove_filter( 'query', $replace );
				// Bypass the option cache as a concurrent request would.
				$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $replacement ) ), array( 'option_name' => Main::LOCK_KEY ) );
			}
			return $query;
		};
		add_filter( 'query', $replace );
		return $replace;
	}
}
