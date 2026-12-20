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

	/**
	 * Logs invalid campaign-list results with their own SQL rather than the last metadata query.
	 *
	 * @param \WP_Query $query Completed campaign list query.
	 */
	public static function log_invalid_results( $query ) {
		$invalid = array();
		foreach ( (array) $query->posts as $record ) {
			$id            = is_object( $record ) ? (int) ( $record->ID ?? 0 ) : (int) $record;
			$post          = $id > 0 ? get_post( $id ) : null;
			$returned_type = is_object( $record ) ? ( $record->post_type ?? null ) : ( $post ? $post->post_type : null );
			if ( ! $post || 'noptin-campaign' !== $post->post_type || 'noptin-campaign' !== $returned_type ) {
				$invalid[] = array(
					'id'                 => $id,
					'post_type'          => $post ? $post->post_type : null,
					'returned_post_type' => $returned_type,
				);
			}
		}

		if ( empty( $invalid ) ) {
			return;
		}

		// SQL may also describe cached/short-circuited results; do not claim it was executed.
		log_noptin_message(
			array(
				'message'             => 'Noptin: rejected invalid campaign list records.',
				'invalid_records'     => $invalid,
				'requested_post_type' => $query->query['post_type'] ?? null,
				'final_post_type'     => $query->get( 'post_type' ),
				'query_sql'           => $query->request,
				'caller'              => wp_debug_backtrace_summary(),
			)
		);
	}
}
