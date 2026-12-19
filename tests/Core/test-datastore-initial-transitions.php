<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** New datastore records have no persisted value before their initial field events. */
class Test_Datastore_Initial_Transitions extends Noptin_Regression_Test_Case {
	/** @var \Hizzle\Store\Collection Isolated real datastore collection. */
	private $collection;
	/** @var array Captured WordPress field events. */
	private $events = array();

	/** Build an isolated temporary table with nonempty schema defaults. */
	public function set_up() {
		parent::set_up();
		$name = 'records_' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
		$store = \Hizzle\Store\Store::init( 'initial_transitions', array( $name => array(
			'object' => '\Hizzle\Store\Record',
			'singular_name' => 'record',
			'props' => array(
				'id' => array( 'type' => 'BIGINT', 'extra' => 'AUTO_INCREMENT', 'nullable' => false ),
				'status' => array( 'type' => 'VARCHAR', 'length' => 20, 'default' => 'subscribed', 'enum' => array( 'pending' => 'Pending', 'subscribed' => 'Subscribed', 'inactive' => 'Inactive' ) ),
				'confirmed' => array( 'type' => 'TINYINT', 'length' => 1, 'default' => false ),
				'choices' => array( 'type' => 'TEXT', 'is_tokens' => true, 'default' => array( 'default' ) ),
			),
		) ) );
		$this->collection = $store->get( $name );
		global $wpdb;
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare(
			'CREATE TEMPORARY TABLE %i (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, status VARCHAR(20), confirmed TINYINT, choices TEXT)',
			$this->collection->get_db_table_name()
		) ) );
	}

	/** Remove the isolated table and restore the shared WordPress hook state. */
	public function tear_down() {
		global $wpdb;
		try {
			if ( $this->collection ) {
				$wpdb->query( $wpdb->prepare( 'DROP TEMPORARY TABLE IF EXISTS %i', $this->collection->get_db_table_name() ) );
			}
		} finally {
			parent::tear_down();
		}
	}

	/**
	 * Observe a field event using the actual datastore hook names.
	 *
	 * @param string $suffix Event suffix.
	 */
	private function listen( $suffix ) {
		add_action( $this->collection->hook_prefix( $suffix, true ), array( $this, 'capture' ), 10, 3 );
	}

	/**
	 * Capture the from/to arguments and verify events are emitted after persistence.
	 *
	 * @param \Hizzle\Store\Record $record Persisted record.
	 * @param mixed $from Previous field value or added/removed choice.
	 * @param mixed $to New field value when provided.
	 */
	public function capture( $record, $from = null, $to = null ) {
		$this->assertGreaterThan( 0, $record->get_id() );
		$this->events[ current_filter() ][] = array( $from, $to );
	}

	/**
	 * Return the captured arguments for one event.
	 *
	 * @param string $suffix Event suffix.
	 * @return array Captured calls.
	 */
	private function seen( $suffix ) {
		return $this->events[ $this->collection->hook_prefix( $suffix, true ) ] ?? array();
	}

	/** Creation never reports a schema default as the previous persisted status. */
	public function test_new_enum_uses_empty_from_and_only_initial_event() {
		$this->listen( 'status_set_to_pending' );
		$this->listen( 'status_changed' );
		$this->listen( 'status_changed_subscribed_to_pending' );
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'pending' );
		$this->assertSame( array(), $this->seen( 'status_set_to_pending' ) );
		$this->assertFalse( is_wp_error( $record->save() ) );
		$this->assertSame( array( array( '', null ) ), $this->seen( 'status_set_to_pending' ) );
		$this->assertSame( array(), $this->seen( 'status_changed' ) );
		$this->assertSame( array(), $this->seen( 'status_changed_subscribed_to_pending' ) );
	}

	/** Explicitly setting the default still fires initialization with no previous value. */
	public function test_explicit_default_is_initialization() {
		$this->listen( 'status_set_to_subscribed' );
		$this->listen( 'status_changed' );
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'subscribed' );
		$record->save();
		$this->assertSame( array( array( '', null ) ), $this->seen( 'status_set_to_subscribed' ) );
		$this->assertSame( array(), $this->seen( 'status_changed' ) );
	}

	/** Initial booleans do not imply a previous false/no state. */
	public function test_boolean_initialization_and_existing_transition() {
		$this->listen( 'confirmed_set_to_yes' );
		$this->listen( 'confirmed_set_to_no' );
		$this->listen( 'confirmed_changed' );
		$this->listen( 'confirmed_changed_yes_to_no' );
		$this->listen( 'confirmed_changed_no_to_yes' );
		$record = $this->collection->get( 0 );
		$record->set( 'confirmed', true );
		$record->save();
		$this->assertSame( array( array( '', null ) ), $this->seen( 'confirmed_set_to_yes' ) );
		$this->assertSame( array(), $this->seen( 'confirmed_changed' ) );
		$record->set( 'confirmed', false );
		$record->save();
		$this->assertSame( array( array( 'yes', null ) ), $this->seen( 'confirmed_set_to_no' ) );
		$this->assertSame( array( array( 'yes', 'no' ) ), $this->seen( 'confirmed_changed' ) );
		$this->assertSame( array( array( null, null ) ), $this->seen( 'confirmed_changed_yes_to_no' ) );
		$record = $this->collection->get( $record->get_id() );
		$record->set( 'confirmed', true );
		$record->save();
		$this->assertSame( array( array( 'yes', 'no' ), array( 'no', 'yes' ) ), $this->seen( 'confirmed_changed' ) );
		$this->assertSame( array( array( null, null ) ), $this->seen( 'confirmed_changed_no_to_yes' ) );
		$record->set( 'confirmed', true );
		$record->save();
		$this->assertCount( 2, $this->seen( 'confirmed_changed' ) );
	}

	/** Token initialization starts with an empty list, not the schema's default choices. */
	public function test_token_initialization_has_no_default_removal() {
		$this->listen( 'added_to_choices' );
		$this->listen( 'removed_from_choices' );
		$this->listen( 'choices_changed' );
		$record = $this->collection->get( 0 );
		$record->set( 'choices', array( 'other' ) );
		$record->save();
		$this->assertSame( array( array( 'other', null ) ), $this->seen( 'added_to_choices' ) );
		$this->assertSame( array(), $this->seen( 'removed_from_choices' ) );
		$this->assertSame( array( array( array(), array( 'other' ) ) ), $this->seen( 'choices_changed' ) );
	}

	/**
	 * Mixed array/scalar transitions preserve scalar members while empty sentinels stay empty.
	 *
	 * Invoke the dispatcher directly to cover mixed legacy values independently of setter sanitization.
	 *
	 * @dataProvider mixed_token_transitions
	 * @param mixed $from Previous value.
	 * @param mixed $to Next value.
	 * @param array $expected_from Normalized previous members.
	 * @param array $expected_to Normalized next members.
	 */
	public function test_mixed_token_transition( $from, $to, $expected_from, $expected_to ) {
		$record = $this->collection->get( 0 );
		$this->assertFalse( is_wp_error( $record->save() ) );
		$this->listen( 'added_to_choices' );
		$this->listen( 'removed_from_choices' );
		$this->listen( 'choices_changed' );
		$method = new ReflectionMethod( \Hizzle\Store\Record::class, 'enum_transition' );
		$method->setAccessible( true );
		$method->invoke( $record, 'choices', array( 'from' => $from, 'to' => $to ) );
		$added = array_values( array_diff( $expected_to, $expected_from ) );
		$removed = array_values( array_diff( $expected_from, $expected_to ) );
		$this->assertSame( $added, array_column( $this->seen( 'added_to_choices' ), 0 ) );
		$this->assertSame( $removed, array_column( $this->seen( 'removed_from_choices' ), 0 ) );
		$expected = $added || $removed ? array( array( $expected_from, $expected_to ) ) : array();
		$this->assertSame( $expected, $this->seen( 'choices_changed' ) );
	}

	/**
	 * Mixed token representations and empty values accepted by the transition dispatcher.
	 *
	 * @return array Named transition cases.
	 */
	public static function mixed_token_transitions() {
		return array(
			'scalar previous member' => array( 'customer', array( 'customer', 'vip' ), array( 'customer' ), array( 'customer', 'vip' ) ),
			'scalar next member' => array( array( 'customer', 'vip' ), 'customer', array( 'customer', 'vip' ), array( 'customer' ) ),
			'empty previous sentinel' => array( '', array( 'customer' ), array(), array( 'customer' ) ),
			'empty next sentinel' => array( array( 'customer' ), '', array( 'customer' ), array() ),
			'null previous sentinel' => array( null, array( 'customer' ), array(), array( 'customer' ) ),
			'null next sentinel' => array( array( 'customer' ), null, array( 'customer' ), array() ),
			'zero previous member' => array( '0', array( '0', 'vip' ), array( '0' ), array( '0', 'vip' ) ),
			'zero next member' => array( array( '0', 'vip' ), '0', array( '0', 'vip' ), array( '0' ) ),
			'equivalent representations' => array( 'customer', array( 'customer' ), array( 'customer' ), array( 'customer' ) ),
			'empty initialization' => array( '', array(), array(), array() ),
		);
	}

	/** Changes on a reloaded existing record keep the actual previous persisted status. */
	public function test_existing_enum_preserves_persisted_from() {
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'pending' );
		$record->save();
		$this->listen( 'status_set_to_subscribed' );
		$this->listen( 'status_changed' );
		$record = $this->collection->get( $record->get_id() );
		$record->set( 'status', 'subscribed' );
		$record->save();
		$this->assertSame( array( array( 'pending', null ) ), $this->seen( 'status_set_to_subscribed' ) );
		$this->assertSame( array( array( 'pending', 'subscribed' ) ), $this->seen( 'status_changed' ) );
	}

	/** Multiple edits before initial persistence still have no previous record value. */
	public function test_initial_edits_use_final_value() {
		$this->listen( 'status_set_to_inactive' );
		$this->listen( 'status_set_to_pending' );
		$this->listen( 'status_changed' );
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'pending' );
		$record->set( 'status', 'inactive' );
		$record->save();
		$this->assertSame( array( array( '', null ) ), $this->seen( 'status_set_to_inactive' ) );
		$this->assertSame( array(), $this->seen( 'status_set_to_pending' ) );
		$this->assertSame( array(), $this->seen( 'status_changed' ) );
	}

	/**
	 * Restoring the persisted value cancels the draft's field notifications.
	 *
	 * @dataProvider reverted_edits
	 * @param string $prop Field name.
	 * @param mixed $original Persisted value.
	 * @param mixed $draft Temporary edit to discard.
	 */
	public function test_reverted_edit_cancels_transition( $prop, $original, $draft ) {
		$record = $this->collection->get( 0 );
		$record->set( $prop, $original );
		$this->assertFalse( is_wp_error( $record->save() ) );
		$this->listen( $prop . '_changed' );
		if ( is_array( $original ) ) {
			$this->listen( 'added_to_' . $prop );
			$this->listen( 'removed_from_' . $prop );
		} else {
			$value = is_bool( $original ) ? ( $original ? 'yes' : 'no' ) : $original;
			$this->listen( $prop . '_set_to_' . $value );
			$value = is_bool( $draft ) ? ( $draft ? 'yes' : 'no' ) : $draft;
			$this->listen( $prop . '_set_to_' . $value );
		}
		$record->set( $prop, $draft );
		$record->set( $prop, $original );
		$this->assertFalse( is_wp_error( $record->save() ) );
		$this->assertSame( array(), $this->events );
		$record = $this->collection->get( $record->get_id() );
		$this->assertSame( $original, maybe_unserialize( $record->get( $prop, 'edit' ) ) );
	}

	/**
	 * Enum, boolean, and token draft changes use the same cancellation path.
	 *
	 * @return array Named edit cases.
	 */
	public static function reverted_edits() {
		return array(
			'enum' => array( 'status', 'pending', 'subscribed' ),
			'boolean' => array( 'confirmed', false, true ),
			'tokens' => array( 'choices', array( 'original' ), array( 'replacement' ) ),
		);
	}

	/**
	 * Field notifications retain their position between collection hooks and after_save.
	 *
	 * @dataProvider persistence_operations
	 * @param bool $existing Whether to update an existing record.
	 */
	public function test_original_hook_order( $existing ) {
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'pending' );
		if ( $existing ) {
			$this->assertFalse( is_wp_error( $record->save() ) );
			$record->set( 'status', 'inactive' );
		}
		$expected = array( $existing ? 'updated' : 'created', 'saved', $existing ? 'status_set_to_inactive' : 'status_set_to_pending' );
		if ( $existing ) {
			$expected[] = 'status_changed_pending_to_inactive';
			$expected[] = 'status_changed';
		}
		$expected[] = 'after_save';
		$order = array();
		foreach ( $expected as $suffix ) {
			add_action( $this->collection->hook_prefix( $suffix, true ), function () use ( &$order, $suffix ) {
				$order[] = $suffix;
			} );
		}
		$this->assertFalse( is_wp_error( $record->save() ) );
		$this->assertSame( $expected, $order );
	}

	/**
	 * Cover both collection persistence paths.
	 *
	 * @return array Named operations.
	 */
	public static function persistence_operations() {
		return array( 'create' => array( false ), 'update' => array( true ) );
	}

	/** Nested saves retain both batches and the original per-save callback order. */
	public function test_nested_update_preserves_transitions_and_hook_order() {
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'pending' );
		$record->save();
		$trace = array();
		$inner = false;
		add_action( $this->collection->hook_prefix( 'updated', true ), function ( $saved ) use ( &$trace, &$inner ) {
			if ( $inner ) {
				$trace[] = 'inner updated';
				return;
			}
			$trace[] = 'outer updated enter';
			$inner = true;
			$saved->set( 'status', 'inactive' );
			$this->assertFalse( is_wp_error( $saved->save() ) );
			$inner = false;
			$trace[] = 'outer updated exit';
		} );
		foreach ( array( 'saved', 'after_save' ) as $suffix ) {
			add_action( $this->collection->hook_prefix( $suffix, true ), function () use ( &$trace, &$inner, $suffix ) {
				$trace[] = ( $inner ? 'inner ' : 'outer ' ) . $suffix;
			} );
		}
		add_action( $this->collection->hook_prefix( 'status_changed', true ), function ( $saved, $from, $to ) use ( &$trace ) {
			$trace[] = $from . ' -> ' . $to;
		}, 10, 3 );
		$record->set( 'status', 'subscribed' );
		$this->assertFalse( is_wp_error( $record->save() ) );
		$this->assertSame( array(
			'outer updated enter', 'inner updated', 'inner saved',
			'subscribed -> inactive', 'inner after_save', 'outer updated exit',
			'outer saved', 'pending -> subscribed', 'outer after_save',
		), $trace );
		$this->assertSame( 'inactive', $this->collection->get( $record->get_id() )->get( 'status' ) );
	}

	/** Callback edits remain drafts until another successful save commits them. */
	public function test_updated_callback_draft_is_not_dispatched_by_outer_save() {
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'pending' );
		$record->save();
		$this->listen( 'status_changed' );
		$hook = $this->collection->hook_prefix( 'updated', true );
		$draft = function ( $saved ) {
			$saved->set( 'status', 'inactive' );
		};
		add_action( $hook, $draft );
		$record->set( 'status', 'subscribed' );
		$this->assertFalse( is_wp_error( $record->save() ) );
		remove_action( $hook, $draft );
		$this->assertSame( array( array( 'pending', 'subscribed' ) ), $this->seen( 'status_changed' ) );
		$this->assertSame( 'subscribed', $this->collection->get( $record->get_id() )->get( 'status' ) );
		$this->assertFalse( is_wp_error( $record->save() ) );
		$this->assertSame( array( array( 'pending', 'subscribed' ), array( 'subscribed', 'inactive' ) ), $this->seen( 'status_changed' ) );
	}

	/** A failed nested write leaves the outer batch intact and the draft available for retry. */
	public function test_failed_nested_save_preserves_outer_transition_and_retry() {
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'pending' );
		$record->save();
		$this->listen( 'status_changed' );
		$updated = $this->collection->hook_prefix( 'updated', true );
		$before = $this->collection->hook_prefix( 'before_save_custom', true );
		$fail = function ( $saved ) {
			if ( 'inactive' === $saved->get( 'status' ) ) {
				throw new \Hizzle\Store\Store_Exception( 'nested_write_failed', 'Isolated nested failure.' );
			}
		};
		$nested = function ( $saved ) {
			$saved->set( 'status', 'inactive' );
			$this->assertWPError( $saved->save() );
		};
		add_action( $before, $fail );
		add_action( $updated, $nested );
		$record->set( 'status', 'subscribed' );
		$this->assertFalse( is_wp_error( $record->save() ) );
		remove_action( $before, $fail );
		remove_action( $updated, $nested );
		$this->assertSame( array( array( 'pending', 'subscribed' ) ), $this->seen( 'status_changed' ) );
		$this->assertSame( 'subscribed', $this->collection->get( $record->get_id() )->get( 'status' ) );
		$this->assertFalse( is_wp_error( $record->save() ) );
		$this->assertSame( array( array( 'pending', 'subscribed' ), array( 'subscribed', 'inactive' ) ), $this->seen( 'status_changed' ) );
	}

	/** Failed creation emits nothing and a successful retry is still initialization. */
	public function test_failed_creation_and_retry() {
		$this->listen( 'status_set_to_pending' );
		$this->listen( 'status_changed' );
		$record = $this->collection->get( 0 );
		$record->set( 'status', 'pending' );
		$hook = $this->collection->hook_prefix( 'before_create', true );
		add_action( $hook, array( $this, 'fail_creation' ) );
		$this->assertWPError( $record->save() );
		$this->assertSame( array(), $this->seen( 'status_set_to_pending' ) );
		remove_action( $hook, array( $this, 'fail_creation' ) );
		$record->save();
		$this->assertSame( array( array( '', null ) ), $this->seen( 'status_set_to_pending' ) );
		$this->assertSame( array(), $this->seen( 'status_changed' ) );
	}

	/**
	 * Prevent the temporary fixture from being inserted.
	 *
	 * @throws \Hizzle\Store\Store_Exception Always for the isolated failure case.
	 */
	public function fail_creation() {
		throw new \Hizzle\Store\Store_Exception( 'initial_transition_test_failed', 'Simulated failure.' );
	}
}
