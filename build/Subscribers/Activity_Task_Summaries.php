<?php

namespace Hizzle\Noptin\Subscribers;

defined( 'ABSPATH' ) || exit;

/** Groups subscriber task snapshots without loading every step's arguments and logs. */
class Activity_Task_Summaries {

	/**
	 * Summarize runs and subscriber iterations before applying the timeline limit.
	 *
	 * @param string $email Subscriber email.
	 * @param int $limit Maximum summaries to hydrate.
	 * @return array|\WP_Error Summaries or a query error.
	 */
	public static function get( $email, $limit ) {
		$subscriber_id = noptin_get_subscriber( $email )->get_id();
		$rows          = self::read_rows( 'subject', array( $email ), $email, $subscriber_id );
		if ( is_wp_error( $rows ) || ! $rows ) {
			return $rows;
		}
		$matching = array_column( $rows, 'id' );
		$known    = array_column( $rows, null, 'id' );
		$checked  = array();
		// Follow recorded ancestry in batches. No recursive SQL or current rule tree is needed.
		while ( $rows ) {
			$missing = array();
			foreach ( $rows as $row ) {
				foreach ( array( $row->parent_id, $row->history_parent_id, $row->retry_of ) as $id ) {
					if ( $id && ! isset( $known[ $id ] ) && ! isset( $checked[ $id ] ) ) {
						$missing[ $id ] = $id;
					}
				}
			}
			$rows = array();
			foreach ( array_chunk( $missing, 200 ) as $batch ) {
				$found = self::read_rows( 'id', $batch, $email, $subscriber_id );
				if ( is_wp_error( $found ) ) {
					return $found;
				}
				$checked += array_fill_keys( $batch, true );
				foreach ( $found as $row ) {
					$known[ $row->id ] = $row;
					$rows[]           = $row;
				}
			}
		}
		$groups = array();
		$scopes = array();
		foreach ( $matching as $id ) {
			$row   = $known[ $id ];
			$start = self::scope_start( $row, $known, $email, $scopes );
			$root  = $row->parent_id ?: $row->id;
			$key   = $root . ':' . $start;

			$groups[ $key ]['rows'][] = $row;
			$groups[ $key ]['start']  = $known[ $start ];
		}
		$summaries = array();
		foreach ( $groups as $key => $group ) {
			$summaries[] = self::summarize( $key, $group );
		}
		usort( $summaries, array( __CLASS__, 'compare' ) );
		$summaries = array_slice( $summaries, 0, $limit );
		$ids       = array_unique( array_column( $summaries, 'latest_id' ) );
		$records   = \Hizzle\Noptin\Tasks\Main::query( array( 'id' => $ids, 'per_page' => count( $ids ) ) );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		$by_id = array();
		foreach ( $records as $record ) {
			$by_id[ $record->get_id() ] = $record;
		}
		// A task may be removed by retention between the projection and record reads.
		$hydrated = array();
		foreach ( $summaries as $summary ) {
			if ( isset( $by_id[ $summary['latest_id'] ] ) ) {
				$summary['task'] = $by_id[ $summary['latest_id'] ];
				$hydrated[]      = $summary;
			}
		}
		return $hydrated;
	}

	/**
	 * Read lightweight edges and dates, including metadata only on iteration boundaries.
	 *
	 * @param string $field Internal lookup field, subject or id.
	 * @param array $values Lookup values.
	 * @param string $email Subscriber whose scope is being reconstructed.
	 * @param int $subscriber_id Subscriber ID for legacy loop argument matching.
	 * @return array|\WP_Error Database snapshots.
	 */
	private static function read_rows( $field, $values, $email, $subscriber_id ) {
		global $wpdb;

		$table  = \Hizzle\Noptin\Tasks\Main::get( 0 )->get_collection()->get_db_table_name();
		$slots  = implode( ', ', array_fill( 0, count( $values ), 'id' === $field ? '%d' : '%s' ) );
		$type   = '"type"[[:space:]]*:[[:space:]]*"subscribers"';
		$needle = '%' . $wpdb->esc_like( strtolower( $email ) ) . '%';
		$where  = "`$field` IN ($slots)";
		$params = array_merge( array( '%' . $wpdb->esc_like( '"iteration"' ) . '%', $needle, $type, $needle, \Hizzle\Noptin\Tasks\Run_History::HOOK ), $values );
		if ( 'subject' === $field ) {
			// Loop tasks retain the trigger subject. Narrow subscriber candidates by ID,
			// then verify the actual innermost provided collection in PHP (never by a LIKE hit alone).
			$where    = "($where OR (args REGEXP %s AND args REGEXP %s) OR LOWER(args) LIKE %s OR LOWER(metadata) LIKE %s)";
			$params[] = $type;
			$params[] = '"item"[[:space:]]*:[[:space:]]*"?' . (int) $subscriber_id . '"?([,}[:space:]])';
			$params[] = $needle;
			$params[] = $needle;
		}
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, parent_id, history_parent_id, retry_of, subject, status,
				date_created, date_modified, date_scheduled,
				CASE WHEN metadata LIKE %s OR LOWER(metadata) LIKE %s THEN metadata ELSE '' END AS iteration_metadata,
				CASE WHEN args REGEXP %s OR LOWER(args) LIKE %s THEN args ELSE '' END AS subscriber_args
				FROM `$table` WHERE hook = %s AND $where",
				$params
			)
		);
		if ( $wpdb->last_error ) {
			return new \WP_Error( 'subscriber_timeline_query_failed', __( 'Could not load subscriber tasks.', 'newsletter-optin-box' ) );
		}
		$scoped = array();
		foreach ( $rows as $row ) {
			$metadata          = json_decode( $row->iteration_metadata, true );
			$row->is_iteration = is_array( $metadata['iteration'] ?? null );
			$args              = json_decode( $row->subscriber_args, true );
			$scope_id          = is_array( $args ) ? self::get_subscriber_scope( $args ) : 0;
			// This read-only projection must never repurpose the task's operational subject.
			$row->scope_email  = $row->subject;
			if ( $scope_id ) {
				$row->scope_email = (int) $subscriber_id === $scope_id ? $email : 'subscriber:' . $scope_id;
			} elseif ( self::contains_email( $args, $email ) || self::contains_email( $metadata, $email ) ) {
				$row->scope_email = $email;
			}
			unset( $row->iteration_metadata, $row->subscriber_args );
			if ( 'id' === $field || 0 === strcasecmp( (string) $row->scope_email, $email ) ) {
				$scoped[] = $row;
			}
		}
		return $scoped;
	}

	/**
	 * Read loop attribution without changing the task's operational subject.
	 *
	 * @param array $args Stored automation arguments.
	 * @return int Innermost subscriber ID, or zero outside a subscriber loop.
	 */
	private static function get_subscriber_scope( $args ) {
		$id = 0;
		foreach ( (array) ( $args['provided_collections'] ?? array() ) as $provided ) {
			if ( is_array( $provided ) && 'subscribers' === ( $provided['type'] ?? '' ) ) {
				$item = $provided['item'] ?? null;
				$id   = ( is_int( $item ) || is_string( $item ) ) && ctype_digit( (string) $item ) ? (int) $item : 0;
			}
		}
		return $id;
	}

	/**
	 * Verify email candidates in decoded data, including recipient keys and recorded messages.
	 *
	 * @param mixed $value Decoded arguments or metadata.
	 * @param string $email Subscriber email.
	 * @return bool Whether a complete address occurs in the stored data.
	 */
	private static function contains_email( $value, $email ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( ( is_string( $key ) && self::contains_email( $key, $email ) ) || self::contains_email( $item, $email ) ) {
					return true;
				}
			}
			return false;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		return (bool) preg_match(
			'/(?<![a-z0-9.!#$%&\'*+\/=?^_`{|}~-])' . preg_quote( $email, '/' ) . '(?![a-z0-9_@-]|\.[a-z0-9])/i',
			$value
		);
	}

	/**
	 * Find this subscriber's nearest iteration, or the beginning of their run scope.
	 *
	 * @param object $row Matching task snapshot.
	 * @param array $known Batched task ancestry.
	 * @param string $email Subscriber email.
	 * @param array $scopes Previously resolved task scopes for this subscriber.
	 * @return int Scope entry task ID.
	 */
	private static function scope_start( $row, $known, $email, &$scopes ) {
		$root   = $row->parent_id ?: $row->id;
		$anchor = $row->id;
		$seen   = array();
		while ( $row && ! isset( $seen[ $row->id ] ) ) {
			if ( strcasecmp( (string) $row->scope_email, $email ) !== 0 || (int) ( $row->parent_id ?: $row->id ) !== (int) $root ) {
				break;
			}
			$seen[ $row->id ] = true;
			// Long linear workflows should resolve each ancestry edge once, not once per step.
			if ( isset( $scopes[ $row->id ] ) ) {
				$anchor = $scopes[ $row->id ];
				break;
			}
			$anchor = $row->id;
			if ( $row->is_iteration ) {
				break;
			}
			$parent = $row->retry_of ?: ( $row->history_parent_id ?: ( $row->id != $root ? $root : 0 ) );
			$row    = $known[ $parent ] ?? null;
		}
		foreach ( $seen as $id => $_ ) {
			$scopes[ $id ] = (int) $anchor;
		}
		return (int) $anchor;
	}

	/**
	 * Reduce one subscriber scope to its first and most relevant current event.
	 *
	 * @param string $key Root and iteration identity.
	 * @param array $group Task snapshots and their scope entry.
	 * @return array Summary with UTC dates and selected task identity.
	 */
	private static function summarize( $key, $group ) {
		$resolved = array();
		foreach ( $group['rows'] as $row ) {
			if ( 'complete' === $row->status && $row->retry_of ) {
				$resolved[ $row->retry_of ] = true;
			}
		}
		$active    = array();
		$has_delay = false;
		foreach ( $group['rows'] as $row ) {
			$has_delay = $has_delay || ( $row->date_scheduled && $row->date_scheduled > $row->date_created );
			if ( in_array( $row->status, array( 'failed', 'canceled' ), true ) && isset( $resolved[ $row->retry_of ?: $row->id ] ) ) {
				continue;
			}
			$active[] = $row;
		}
		$status = \Hizzle\Noptin\Tasks\Run_History::status_from_states( array_column( $active, 'status' ), $group['start']->status );
		$latest = null;
		$date   = '';
		foreach ( $active as $row ) {
			// Outstanding work takes precedence over completed siblings. Pending uses the NEXT date.
			if ( in_array( $status, array( 'running', 'pending', 'manual' ), true ) && $row->status !== $status ) {
				continue;
			}
			$candidate = 'pending' === $status ? ( $row->date_scheduled ?: $row->date_created ) : $row->date_modified;
			if ( ! $latest || ( 'pending' === $status ? $candidate < $date : $candidate > $date ) || ( $candidate === $date && $row->id > $latest->id ) ) {
				$latest = $row;
				$date   = $candidate;
			}
		}
		$created = $group['start']->date_created;
		$single  = ! $has_delay && count( $group['rows'] ) <= 2;
		if ( $single && 'running' === $status ) {
			$date = $created;
		}
		return array(
			'key'       => $key,
			'latest_id' => (int) $latest->id,
			'status'    => $status,
			'created'   => $created,
			'date'      => $date,
			'single'    => $single,
			'sort_date' => $single ? $date : max( $date, $created ),
		);
	}

	/**
	 * Order candidate summaries by their newest displayed event before limiting.
	 *
	 * @param array $a First summary.
	 * @param array $b Second summary.
	 * @return int Sort comparison.
	 */
	private static function compare( $a, $b ) {
		return strcmp( $b['sort_date'], $a['sort_date'] ) ?: ( $b['latest_id'] <=> $a['latest_id'] );
	}
}
