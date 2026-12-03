<?php

namespace Hizzle\Noptin\Abilities;

defined( 'ABSPATH' ) || exit;

/** Registers Noptin's WordPress abilities. */
class Main {
	/** Connect the module to the Abilities API registration hooks. */
	public static function init() {
		add_filter( 'noptin_write_abilities', array( __CLASS__, 'write_operations' ), 10, 2 );
		add_filter( 'hizzle_store_collection_ability_write_fields', array( Subscribers::class, 'write_fields' ), 10, 3 );
		add_filter( 'hizzle_store_prop_abilities_description', array( Subscribers::class, 'describe_segment' ), 10, 3 );
		add_filter( 'hizzle_store_collection_abilities_description', array( Subscribers::class, 'describe_collection' ), 10, 3 );
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( Subscribers::class, 'register' ), 20 );
		add_action( 'wp_abilities_api_init', array( Automation_Events::class, 'register' ) );
	}

	/**
	 * Keep generated email activity out of agent-facing create and update operations.
	 *
	 * @param string[]                 $operations Enabled Datastore writes.
	 * @param \Hizzle\Store\Collection $collection Collection being registered.
	 * @return string[]
	 */
	public static function write_operations( $operations, $collection ) {
		return 'email_logs' === $collection->get_name() ? array_values( array_diff( $operations, array( 'create', 'update' ) ) ) : $operations;
	}

	/** Register the category shared by Noptin abilities. */
	public static function register_category() {
		wp_register_ability_category(
			'noptin',
			array(
				'label'       => 'Noptin',
				'description' => 'Manage newsletter data in Noptin.',
			)
		);
	}
}
