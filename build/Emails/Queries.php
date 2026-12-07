<?php
/** Campaign query isolation. */
namespace Hizzle\Noptin\Emails;

defined( 'ABSPATH' ) || exit;

/** Keeps campaign storage queries independent of front-end content filters. */
class Queries {

	/** @var \SplObjectStorage|null Prepared arguments indexed by query instance. */
	private static $prepared;

	/** Registers protection for REST, cron, and public campaign queries alike. */
	public static function init() {
		add_action( 'pre_get_posts', array( __CLASS__, 'capture' ), PHP_INT_MIN );
		add_action( 'pre_get_posts', array( __CLASS__, 'restore' ), PHP_INT_MAX );
	}

	/**
	 * Captures the caller's constraints before content plugins alter them.
	 *
	 * @param \WP_Query $query Current query.
	 */
	public static function capture( $query ) {
		// Use the original request: another callback may subsequently replace post_type.
		if ( array( 'noptin-campaign' ) !== (array) ( $query->query['post_type'] ?? array() ) ) {
			return;
		}

		if ( null === self::$prepared ) {
			self::$prepared = new \SplObjectStorage();
		}

		// Noptin owns campaign visibility. Languages filter recipients, not campaigns.
		$query->set( 'post_type', 'noptin-campaign' );
		$query->set( 'suppress_filters', true );
		self::$prepared[ $query ] = $query->query_vars;
	}

	/**
	 * Restores prepared restrictions before SQL and pagination totals are built.
	 *
	 * @param \WP_Query $query Current query.
	 */
	public static function restore( $query ) {
		if ( null === self::$prepared || ! self::$prepared->offsetExists( $query ) ) {
			return;
		}

		// Restoring only post_type leaves injected language, author, or meta restrictions.
		// Index by instance so nested queries cannot overwrite the outer snapshot.
		$query->query_vars = self::$prepared[ $query ];
		unset( self::$prepared[ $query ] );
	}
}
