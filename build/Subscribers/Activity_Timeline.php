<?php

namespace Hizzle\Noptin\Subscribers;

defined( 'ABSPATH' ) || exit;

/** Builds recent email history from existing logs, automation, and sequence tasks. */
class Activity_Timeline {

	/** Maximum entries returned by the initial, array-based record tab endpoint. */
	const LIMIT = 100;

	/**
	 * Merge both sources before limiting, so one source cannot crowd out newer events.
	 *
	 * @param Subscriber|int|string $subscriber Subscriber object, ID, or email address (including non-subscribers).
	 * @return array|\WP_Error Timeline entries or a query error.
	 */
	public static function get( $subscriber ) {

		// An email is sufficient for logs and tasks; never require or create a subscriber record.
		if ( is_string( $subscriber ) && is_email( $subscriber ) ) {
			$email = $subscriber;
		} else {
			if ( ( is_int( $subscriber ) || ( is_string( $subscriber ) && ctype_digit( $subscriber ) ) ) && (int) $subscriber > 0 ) {
				$subscriber = noptin_get_subscriber( (int) $subscriber );
			}
			if ( ! $subscriber instanceof Subscriber || ! $subscriber->exists() ) {
				return array();
			}
			$email = $subscriber->get_email();
		}

		if ( ! is_email( $email ) ) {
			return array();
		}

		$logs = \Hizzle\Noptin\Emails\Logs\Main::query(
			array(
				'email'    => $email,
				'per_page' => self::LIMIT,
				'orderby'  => array(
					'date_created' => 'DESC',
					'id'           => 'DESC',
				),
			)
		);
		if ( is_wp_error( $logs ) ) {
			return $logs;
		}
		$tasks     = array();
		$summaries = array();
		// Subscriber access must not bypass the existing task-log read capability.
		$collection = \Hizzle\Noptin\Tasks\Main::get( 0 )->get_collection();
		if ( current_user_can( $collection->capabilities['read'] ?? $collection->capabillity ) ) {
			$tasks     = self::get_sequence_tasks( $email, $collection );
			$summaries = Activity_Task_Summaries::get( $email, self::LIMIT );
		}

		if ( is_wp_error( $tasks ) ) {
			return $tasks;
		}
		if ( is_wp_error( $summaries ) ) {
			return $summaries;
		}

		$roots = self::get_roots( array_column( $summaries, 'task' ) );
		if ( is_wp_error( $roots ) ) {
			return $roots;
		}

		$workflow_names = array();
		if ( $roots && current_user_can( get_noptin_collection_capability( 'automation_rules' ) ) ) {
			// Resolve display names once per batch, rather than once per step or timeline entry.
			$ids   = array_values( array_unique( array_filter( $roots ) ) );
			$rules = $ids ? noptin_get_automation_rules( array( 'id' => $ids, 'per_page' => count( $ids ) ) ) : array();
			if ( ! is_wp_error( $rules ) ) {
				foreach ( $rules as $rule ) {
					$workflow_names[ $rule->get_id() ] = $rule->get_workflow_name();
				}
			}
		}

		$entries   = array();
		$campaigns = array();
		foreach ( $logs as $log ) {
			$entries[] = self::log_entry( $log, $campaigns );
		}

		foreach ( $tasks as $task ) {
			$entries = array_merge( $entries, self::task_entries( $task, $roots ) );
		}
		foreach ( $summaries as $summary ) {
			$entries = array_merge( $entries, self::task_entries( $summary['task'], $roots, $summary, $workflow_names ) );
		}
		$entries = array_filter( $entries );
		usort( $entries, array( __CLASS__, 'compare_entries' ) );
		$entries = array_slice( $entries, 0, self::LIMIT );
		foreach ( $entries as &$entry ) {
			unset( $entry['_timestamp'], $entry['_id'] );
		}
		unset( $entry );
		return $entries;
	}

	/**
	 * Select standalone sequence tasks by their newest displayed event.
	 *
	 * @param string $email Subscriber email.
	 * @param \Hizzle\Store\Collection $collection Registered tasks collection.
	 * @return array|\WP_Error Bounded task records or a database error.
	 */
	private static function get_sequence_tasks( $email, $collection ) {
		global $wpdb;

		// An old task with a future schedule must not disappear behind recently edited tasks.
		// This mirrors task_entries(), including the special handling of running/manual tasks.
		$table = $collection->get_db_table_name();
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM `$table` WHERE subject = %s AND hook = %s
				ORDER BY CASE
					WHEN status = 'running' THEN date_created
					WHEN status = 'manual' OR date_scheduled IS NULL OR date_scheduled <= date_created THEN date_modified
					ELSE GREATEST(date_created, date_scheduled)
				END DESC, id DESC LIMIT %d",
				$email,
				'noptin_send_sequence_email',
				self::LIMIT
			)
		);
		if ( $wpdb->last_error ) {
			return new \WP_Error( 'subscriber_timeline_query_failed', 'Could not load subscriber tasks.' );
		}
		return $ids ? \Hizzle\Noptin\Tasks\Main::query( array( 'id' => array_map( 'intval', $ids ), 'per_page' => count( $ids ) ) ) : array();
	}

	/**
	 * Resolve root workflow IDs in one batch, including roots outside this subscriber scope.
	 *
	 * @param \Hizzle\Noptin\Tasks\Task[] $tasks Subscriber tasks.
	 * @return array|\WP_Error Root task IDs mapped to workflow IDs.
	 */
	private static function get_roots( $tasks ) {
		$roots   = array();
		$parents = array();
		foreach ( $tasks as $task ) {
			if ( \Hizzle\Noptin\Tasks\Run_History::HOOK !== $task->get_hook() ) {
				continue;
			}
			if ( $task->get_parent_id() ) {
				$parents[] = $task->get_parent_id();
			} else {
				$roots[ $task->get_id() ] = $task->get_primary_id();
			}
		}
		$missing = array_values( array_diff( array_unique( $parents ), array_keys( $roots ) ) );
		if ( $missing ) {
			$records = \Hizzle\Noptin\Tasks\Main::query(
				array(
					'id'       => $missing,
					'hook'     => \Hizzle\Noptin\Tasks\Run_History::HOOK,
					'per_page' => count( $missing ),
				)
			);
			if ( is_wp_error( $records ) ) {
				return $records;
			}
			foreach ( $records as $root ) {
				$roots[ $root->get_id() ] = $root->get_primary_id();
			}
		}
		return $roots;
	}

	/**
	 * Format an email or subscriber lifecycle log without reading legacy activity.
	 *
	 * @param \Hizzle\Noptin\Emails\Logs\Log $log Stored log.
	 * @param array $campaigns Cached campaign descriptions.
	 * @return array|null Timeline entry, or null for an invalid date.
	 */
	private static function log_entry( $log, &$campaigns ) {
		$activity = $log->get( 'activity' );
		$labels   = array(
			'subscriber_activated'   => array( __( 'Subscribed to the newsletter', 'newsletter-optin-box' ), 'yes-alt', 'success' ),
			'subscriber_deactivated' => array( __( 'Unsubscribed from the newsletter', 'newsletter-optin-box' ), 'minus', 'warning' ),
			'send'                   => '1' === (string) $log->get( 'activity_info' )
				? array( __( 'Email sent', 'newsletter-optin-box' ), 'email-alt', 'success' )
				: array( __( 'Email send failed', 'newsletter-optin-box' ), 'warning', 'error' ),
			'send_skipped'           => array( __( 'Email not sent', 'newsletter-optin-box' ), 'email', 'warning' ),
			'open'                   => array( __( 'Email opened', 'newsletter-optin-box' ), 'visibility', 'neutral' ),
			'click'                  => array( __( 'Link clicked', 'newsletter-optin-box' ), 'admin-links', 'neutral' ),
			'unsubscribe'            => array( __( 'Unsubscribed from a campaign', 'newsletter-optin-box' ), 'minus', 'warning' ),
			'bounce'                 => array( __( 'Email bounced', 'newsletter-optin-box' ), 'warning', 'error' ),
			'complain'               => array( __( 'Email marked as spam', 'newsletter-optin-box' ), 'flag', 'error' ),
			'purchase'               => array( __( 'Purchase recorded', 'newsletter-optin-box' ), 'cart', 'success' ),
		);

		$label = $labels[ $activity ] ?? array( str_replace( '_', ' ', (string) $activity ), 'marker', 'neutral' );
		$entry = self::entry( 'log:' . $log->get_id(), $log->get_id(), $log->get( 'date_created' ), $label );
		if ( ! $entry ) {
			return null;
		}

		$description = array();
		$campaign_id = (int) $log->get( 'campaign_id' );
		if ( $campaign_id ) {
			if ( ! array_key_exists( $campaign_id, $campaigns ) ) {
				$title                     = $log->get_campaign_title();
				$url                       = current_user_can( 'edit_post', $campaign_id ) ? $log->get_campaign_url() : '';
				$campaigns[ $campaign_id ] = $url
					? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>'
					: esc_html( $title );
			}
			$description[] = $campaigns[ $campaign_id ];
		}
		if ( 'send' !== $activity && 'send_skipped' !== $activity ) {
			$description[] = $log->get_formatted_activity_info();
		}
		$description = array_filter( $description );
		if ( $description ) {
			$entry['description'] = array( 'rendered' => wp_kses_post( implode( ' · ', $description ) ) );
		}
		$error = $log->get_meta( 'error' );
		if ( is_string( $error ) && '' !== $error ) {
			$entry['details'] = $error;
		}
		return $entry;
	}

	/**
	 * Format bounded run summaries or standalone sequence delivery tasks.
	 *
	 * @param \Hizzle\Noptin\Tasks\Task $task Subscriber automation or sequence task.
	 * @param array $roots Root task IDs mapped to workflow IDs.
	 * @param array|null $summary Optional grouped automation run or iteration summary.
	 * @param array $workflow_names Permission-aware workflow names keyed by rule ID.
	 * @return array Timeline entries with the recorded logs and current task status.
	 */
	private static function task_entries( $task, $roots, $summary = null, $workflow_names = array() ) {
		$status = $summary['status'] ?? $task->get_status();
		$labels = array(
			'pending'  => array( __( 'Automation scheduled', 'newsletter-optin-box' ), 'clock', 'neutral' ),
			'manual'   => array( __( 'Automation waiting', 'newsletter-optin-box' ), 'clock', 'warning' ),
			'running'  => array( __( 'Automation running', 'newsletter-optin-box' ), 'update', 'neutral' ),
			'complete' => array( __( 'Automation completed', 'newsletter-optin-box' ), 'yes-alt', 'success' ),
			'failed'   => array( __( 'Automation failed', 'newsletter-optin-box' ), 'warning', 'error' ),
			'canceled' => array( __( 'Automation canceled', 'newsletter-optin-box' ), 'dismiss', 'neutral' ),
		);
		$label       = $labels[ $status ] ?? array( __( 'Automation updated', 'newsletter-optin-box' ), 'update', 'neutral' );
		$is_sequence = 'noptin_send_sequence_email' === $task->get_hook();
		if ( $is_sequence ) {
			$sequence_labels = array(
				'pending'  => __( 'Sequence email scheduled', 'newsletter-optin-box' ),
				'manual'   => __( 'Sequence email waiting', 'newsletter-optin-box' ),
				'running'  => __( 'Sequence email running', 'newsletter-optin-box' ),
				'complete' => __( 'Sequence email completed', 'newsletter-optin-box' ),
				'failed'   => __( 'Sequence email failed', 'newsletter-optin-box' ),
				'canceled' => __( 'Sequence email canceled', 'newsletter-optin-box' ),
			);
			$label[0] = $sequence_labels[ $task->get_status() ] ?? __( 'Sequence email updated', 'newsletter-optin-box' );
		} elseif ( 'complete' === $status && 'complete' === $task->get_status() ) {
			// These recorded action IDs remain meaningful even when the add-on is inactive.
			$sequence_actions = array(
				'add_to_sequence'           => __( 'Joined sequence', 'newsletter-optin-box' ),
				'remove_from_sequence'      => __( 'Left sequence', 'newsletter-optin-box' ),
				'remove_from_all_sequences' => __( 'Left all sequences', 'newsletter-optin-box' ),
			);
			$label[0] = $sequence_actions[ $task->get_meta( 'action_id' ) ] ?? $label[0];
		}
		$description = array();
		// Resolve the recorded action, never the workflow's currently edited action.
		$action = $is_sequence ? null : \Hizzle\Noptin\Automation_Rules\Actions\Main::get( $task->get_meta( 'action_id' ) );
		$root_id = $task->get_parent_id() ?: $task->get_id();
		$rule_id = $is_sequence ? 0 : ( $roots[ $root_id ] ?? 0 );
		if ( $is_sequence ) {
			foreach ( array_unique( array_filter( array( $task->get_primary_id(), $task->get_secondary_id() ) ) ) as $campaign_id ) {
				$title = get_the_title( $campaign_id );
				if ( $title ) {
					$description[] = esc_html( $title );
				}
			}
		}
		$run_action = null;
		if ( $rule_id && current_user_can( get_noptin_collection_capability( 'automation_rules' ) ) ) {
			$url           = add_query_arg(
				array(
					'page'          => 'noptin-automation-rules',
					'hizzlewp_path' => '/runs/' . $rule_id . '/' . $root_id,
				),
				admin_url( 'admin.php' )
			);
			$run_action = array( 'href' => $url, 'label' => __( 'View run', 'newsletter-optin-box' ) );
			if ( ! empty( $workflow_names[ $rule_id ] ) ) {
				$description[] = esc_html( $workflow_names[ $rule_id ] );
			}
		}
		$scheduled = $task->get_date_scheduled();
		if ( 'pending' === $status && $scheduled instanceof \DateTimeInterface ) {
			$description[] = esc_html(
				sprintf(
				/* translators: %s: scheduled date and time in the site timezone. */
					__( 'Scheduled for %s', 'newsletter-optin-box' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $scheduled->getTimestamp() )
				)
			);
		}
		$messages = array();
		// Summaries already hydrate only their selected task. Do not load every step's output.
		foreach ( $task->get_logs() as $log ) {
			if ( is_array( $log ) && isset( $log['message'] ) && is_scalar( $log['message'] ) ) {
				$messages[] = (string) $log['message'];
			}
		}
		$created = $task->get_date_created();
		$dates   = array( '' => array( $task->get_date_modified(), $label ) );
		$prefix  = 'task:' . $task->get_id();
		if ( $summary ) {
			$prefix  = 'run:' . $summary['key'];
			$created = new \DateTimeImmutable( $summary['created'], new \DateTimeZone( 'UTC' ) );
			$latest  = new \DateTimeImmutable( $summary['date'], new \DateTimeZone( 'UTC' ) );
			$dates   = $summary['single'] ? array( '' => array( $latest, $label ) ) : array(
				':created' => array( $created, array( __( 'Automation created', 'newsletter-optin-box' ), 'clock', 'neutral' ) ),
				':latest'  => array( $latest, $label ),
			);
		} elseif ( 'running' === $task->get_status() ) {
			$dates = array( ':created' => array( $created, $label ) );
		} elseif ( 'manual' !== $task->get_status() && $created instanceof \DateTimeInterface && $scheduled instanceof \DateTimeInterface && $scheduled->getTimestamp() > $created->getTimestamp() ) {
			// Compare with creation, not now: a completed delay still has two historical dates.
			$dates = array(
				':created'   => array( $created, array( $is_sequence ? __( 'Sequence email queued', 'newsletter-optin-box' ) : __( 'Automation created', 'newsletter-optin-box' ), 'clock', 'neutral' ) ),
				':scheduled' => array( $scheduled, $label ),
			);
		}
		$entries = array();
		foreach ( $dates as $suffix => $event ) {
			$entry = self::entry( $prefix . $suffix, $task->get_id(), $event[0], $event[1] );
			if ( ! $entry ) {
				continue;
			}
			if ( ! $is_sequence ) {
				$entry['variant'] = 'card';
				$entry['status']  = ':created' === $suffix ? __( 'Created' ) : ( \Hizzle\Noptin\Tasks\Main::get_statuses()[ $status ] ?? $status );
				if ( $action && ':created' !== $suffix ) {
					$entry['meta'] = $action->get_name();
				}
				if ( $run_action ) {
					$entry['action'] = $run_action;
				}
				if ( $messages && ':created' !== $suffix ) {
					$entry['logs'] = $messages;
				}
			}
			if ( $description ) {
				$entry['description'] = array( 'rendered' => implode( ' · ', $description ) );
			}
			if ( $messages && $is_sequence ) {
				$entry['details'] = array( 'rendered' => '<pre>' . esc_html( implode( "\n", $messages ) ) . '</pre>' );
			}
			$entries[] = $entry;
		}
		return $entries;
	}

	/**
	 * Prepare shared fields using the site's locale and timezone.
	 *
	 * @param string $id Source-prefixed event ID.
	 * @param int $numeric_id Original source ID for stable ordering.
	 * @param \DateTimeInterface|null $date Stored event date.
	 * @param array $label Event title, icon, and tone.
	 * @return array|null Base timeline entry.
	 */
	private static function entry( $id, $numeric_id, $date, $label ) {
		if ( ! $date instanceof \DateTimeInterface ) {
			return null;
		}
		$timestamp = $date->getTimestamp();
		$day       = wp_date( 'Y-m-d', $timestamp );
		$today     = wp_date( 'Y-m-d' );
		$yesterday = wp_date( 'Y-m-d', ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->getTimestamp() );
		$group     = $day === $today ? __( 'Today', 'newsletter-optin-box' ) : ( $day === $yesterday ? __( 'Yesterday', 'newsletter-optin-box' ) : wp_date( get_option( 'date_format' ), $timestamp ) );
		return array(
			'id'         => $id,
			'title'      => $label[0],
			'icon'       => $label[1],
			'tone'       => $label[2],
			'group'      => $group,
			'dateTime'   => wp_date( DATE_ATOM, $timestamp ),
			'dateLabel'  => wp_date( get_option( 'time_format' ), $timestamp ),
			'_timestamp' => $timestamp,
			'_id'        => $numeric_id,
		);
	}

	/**
	 * Order entries newest first, resolving same-second events deterministically.
	 *
	 * @param array $a First entry.
	 * @param array $b Second entry.
	 * @return int Sort comparison.
	 */
	private static function compare_entries( $a, $b ) {
		return ( $b['_timestamp'] <=> $a['_timestamp'] ) ?: ( $b['_id'] <=> $a['_id'] ) ?: strcmp( $a['id'], $b['id'] );
	}
}
