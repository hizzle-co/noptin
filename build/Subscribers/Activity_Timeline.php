<?php

namespace Hizzle\Noptin\Subscribers;

defined( 'ABSPATH' ) || exit;

/** Builds a recent subscriber timeline from existing logs and automation tasks. */
class Activity_Timeline {

	/** Maximum entries returned by the initial, array-based record tab endpoint. */
	const LIMIT = 100;

	/**
	 * Merge both sources before limiting, so one source cannot crowd out newer events.
	 *
	 * @param Subscriber $subscriber Subscriber whose history is requested.
	 * @return array|\WP_Error Timeline entries or a query error.
	 */
	public static function get( $subscriber ) {
		if ( ! $subscriber->exists() || ! is_email( $subscriber->get_email() ) ) {
			return array();
		}
		$logs = \Hizzle\Noptin\Emails\Logs\Main::query(
			array(
				'email'    => $subscriber->get_email(),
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
		$tasks = array();
		// Subscriber access must not bypass the existing task-log read capability.
		$collection = \Hizzle\Noptin\Tasks\Main::get( 0 )->get_collection();
		if ( current_user_can( $collection->capabilities['read'] ?? $collection->capabillity ) ) {
			$tasks = \Hizzle\Noptin\Tasks\Main::query(
				array(
					'subject'  => $subscriber->get_email(),
					'hook'     => \Hizzle\Noptin\Tasks\Run_History::HOOK,
					'per_page' => self::LIMIT,
					'orderby'  => array(
						'date_modified' => 'DESC',
						'id'            => 'DESC',
					),
				)
			);
		}

		if ( is_wp_error( $tasks ) ) {
			return $tasks;
		}

		$roots = self::get_roots( $tasks );
		if ( is_wp_error( $roots ) ) {
			return $roots;
		}

		$entries   = array();
		$campaigns = array();
		foreach ( $logs as $log ) {
			$entries[] = self::log_entry( $log, $campaigns );
		}

		foreach ( $tasks as $task ) {
			$entries[] = self::task_entry( $task, $roots );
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
	 * Resolve root workflow IDs in one batch, including roots outside this subscriber scope.
	 *
	 * @param \Hizzle\Noptin\Tasks\Task[] $tasks Subscriber tasks.
	 * @return array|\WP_Error Root task IDs mapped to workflow IDs.
	 */
	private static function get_roots( $tasks ) {
		$roots   = array();
		$parents = array();
		foreach ( $tasks as $task ) {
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
	 * Show one current task state, with recorded execution logs and a root-run link.
	 *
	 * @param \Hizzle\Noptin\Tasks\Task $task Subscriber automation task.
	 * @param array $roots Root task IDs mapped to workflow IDs.
	 * @return array|null Timeline entry, or null for an invalid date.
	 */
	private static function task_entry( $task, $roots ) {
		$labels = array(
			'pending'  => array( __( 'Automation scheduled', 'newsletter-optin-box' ), 'clock', 'neutral' ),
			'manual'   => array( __( 'Automation waiting', 'newsletter-optin-box' ), 'clock', 'warning' ),
			'running'  => array( __( 'Automation running', 'newsletter-optin-box' ), 'update', 'neutral' ),
			'complete' => array( __( 'Automation completed', 'newsletter-optin-box' ), 'yes-alt', 'success' ),
			'failed'   => array( __( 'Automation failed', 'newsletter-optin-box' ), 'warning', 'error' ),
			'canceled' => array( __( 'Automation canceled', 'newsletter-optin-box' ), 'dismiss', 'neutral' ),
		);
		$label  = $labels[ $task->get_status() ] ?? array( __( 'Automation updated', 'newsletter-optin-box' ), 'update', 'neutral' );
		$entry  = self::entry( 'task:' . $task->get_id(), $task->get_id(), $task->get_date_modified(), $label );
		if ( ! $entry ) {
			return null;
		}
		$description = array();
		// Resolve the recorded action, never the workflow's currently edited action.
		$action = \Hizzle\Noptin\Automation_Rules\Actions\Main::get( $task->get_meta( 'action_id' ) );
		if ( $action ) {
			$description[] = esc_html( $action->get_name() );
		}
		$root_id = $task->get_parent_id() ?: $task->get_id();
		$rule_id = $roots[ $root_id ] ?? 0;
		if ( $rule_id && current_user_can( get_noptin_collection_capability( 'automation_rules' ) ) ) {
			$url           = add_query_arg(
				array(
					'page'          => 'noptin-automation-rules',
					'hizzlewp_path' => '/runs/' . $rule_id . '/' . $root_id,
				),
				admin_url( 'admin.php' )
			);
			$description[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'View run', 'newsletter-optin-box' ) . '</a>';
		}
		$scheduled = $task->get_date_scheduled();
		if ( 'pending' === $task->get_status() && $scheduled instanceof \DateTimeInterface ) {
			$description[] = esc_html(
				sprintf(
				/* translators: %s: scheduled date and time in the site timezone. */
					__( 'Scheduled for %s', 'newsletter-optin-box' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $scheduled->getTimestamp() )
				)
			);
		}
		if ( $description ) {
			$entry['description'] = array( 'rendered' => implode( ' · ', $description ) );
		}
		$messages = array();
		foreach ( $task->get_logs() as $log ) {
			if ( is_array( $log ) && isset( $log['message'] ) && is_scalar( $log['message'] ) ) {
				$messages[] = (string) $log['message'];
			}
		}
		if ( $messages ) {
			$entry['details'] = array( 'rendered' => '<pre>' . esc_html( implode( "\n", $messages ) ) . '</pre>' );
		}
		return $entry;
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
