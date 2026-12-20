<?php

namespace Hizzle\Noptin\Dashboard;

defined( 'ABSPATH' ) || exit;

/** Prime the existing API Fetch cache for reports visible on the initial dashboard. */
class Preload {
	/**
	 * Install one-use responses; subsequent SWR refreshes still use the live endpoints.
	 *
	 * @param array $data Dashboard boot data, including campaign or email scope.
	 */
	public static function load( $data ) {
		if ( ! current_user_can_manage_noptin() ) {
			return;
		}
		$preloads = array_reduce( self::get_paths( $data ), 'rest_preload_api_request', array() );
		wp_add_inline_script(
			'wp-api-fetch',
			'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( ' . wp_json_encode( $preloads ) . ' ) );',
			'after'
		);
	}

	/**
	 * Match the initial requests made by dashboard hooks, including their aggregation scopes.
	 *
	 * @param array                   $data Dashboard boot data.
	 * @param \DateTimeImmutable|null $now Optional reference instant for deterministic callers.
	 * @return string[] Unique REST paths without the API Fetch locale middleware's later additions.
	 */
	public static function get_paths( $data, $now = null ) {
		$now      = ( $now ?: current_datetime() )->setTimezone( wp_timezone() );
		$campaign = $data['campaign'] ?? array();
		$email    = $data['email']['address'] ?? '';
		$activity = $campaign['activity'] ?? '';
		$range    = $campaign['date_range'] ?? array(
			'start'   => $now->modify( '-30 days' )->format( 'Y-m-d' ),
			'end'     => $now->format( 'Y-m-d' ),
			'groupBy' => 'day',
		);
		$scope    = $email ? array( 'email' => $email ) : array();
		if ( ! empty( $campaign['id'] ) ) {
			$scope['campaign_id'] = empty( $campaign['children_ids'] )
				? $campaign['id']
				: array_merge( array( $campaign['id'] ), $campaign['children_ids'] );
		}
		$dates = self::date_filters( $range );
		$paths = array( '/wp/v2/noptin-campaign/browser' );

		if ( empty( $campaign['id'] ) ) {
			// Metric cards share selected-period and previous-period unique-recipient reports.
			$duration = (int) ( ( strtotime( $range['end'] . ' UTC' ) - strtotime( $range['start'] . ' UTC' ) ) / DAY_IN_SECONDS ) + 1;
			$previous = array(
				'start' => gmdate( 'Y-m-d', strtotime( $range['start'] . ' UTC' ) - $duration * DAY_IN_SECONDS ),
				'end'   => gmdate( 'Y-m-d', strtotime( $range['start'] . ' UTC' ) - DAY_IN_SECONDS ),
			);
			$paths    = array_merge(
				$paths,
				self::reports( $email ? array( 'email' => $email ) : array(), $dates, false ),
				self::reports( $email ? array( 'email' => $email ) : array(), self::date_filters( $previous ), false ),
				// The visible send sparkline shares these reports with the Campaigns tab.
				self::reports( $email ? array( 'email' => $email ) : array(), $dates, $range['groupBy'] )
			);
			if ( ! $email ) {
				$subscribers = array(
					'aggregate' => array( 'id' => 'COUNT' ),
					'groupby'   => array( 'status' => 'status' ),
				);
				$paths[]     = self::path( '/noptin/v1/subscribers/aggregate', $subscribers );
				if ( ! $activity ) {
					$cohorts                            = $subscribers;
					$cohorts['groupby']['date_created'] = $range['groupBy'];
					$paths[]                            = self::path( '/noptin/v1/subscribers/aggregate', $cohorts + $dates );
				}
				// Lifecycle growth shares the current audience count and reconstructs earlier totals.
				$growth  = array(
					'aggregate' => array( 'id' => 'COUNT' ),
					'activity'  => array( 'subscriber_activated', 'subscriber_deactivated' ),
					'groupby'   => array(
						'activity'     => 'activity',
						'date_created' => $range['groupBy'],
					),
				);
				$paths[] = self::path( '/noptin/v1/email_logs/aggregate', $growth + $dates );
				unset( $growth['groupby']['date_created'] );
				$growth['date_created_after'] = gmdate( 'Y-m-d\TH:i:s.000\Z', strtotime( $dates['date_created_before'] ) - 1 );
				$paths[]                      = self::path( '/noptin/v1/email_logs/aggregate', $growth );
			}
		}

		// Sidebar delivery warnings use the selected range, even when the campaign funnel is all-time.
		$paths = array_merge( $paths, self::reports( $scope, $dates, false, $activity ) );
		if ( ! empty( $campaign['id'] ) || $activity || $email ) {
			$paths = array_merge( $paths, self::reports( $scope, $dates, $range['groupBy'], $activity ) );
		}
		if ( ! empty( $campaign['id'] ) && ! $activity && ! $email ) {
			$paths = array_merge( $paths, self::reports( $scope, array(), false ) );
		}

		// Tables load asynchronously so their pagination and queries do not block the page response.
		return array_values( array_unique( $paths ) );
	}

	/**
	 * Mirror chart event totals and distinct summary requests, keeping failed sends excluded.
	 *
	 * @param array        $scope Email or campaign filters.
	 * @param array        $dates Optional selected-period boundaries.
	 * @param string|false $group Chart interval, or false for whole-period campaign summaries.
	 * @param string       $activity Optional single activity.
	 * @return string[] Report paths.
	 */
	private static function reports( $scope, $dates, $group, $activity = '' ) {
		$query = $scope + array(
			'aggregate' => self::email_aggregate( 'count_unique', 'count_id' ),
			'groupby'   => array(
				'activity'                              => 'activity',
				$group ? 'date_created' : 'campaign_id' => $group ?: 'campaign_id',
			),
		) + $dates;
		if ( $activity ) {
			$query['activity'] = $activity;
			if ( 'send' === $activity ) {
				$query['activity_info'] = '1';
			}
			return array( self::path( '/noptin/v1/email_logs/aggregate', $query ) );
		}
		return array(
			self::path(
				'/noptin/v1/email_logs/aggregate',
				$query + array(
					'activity'      => 'send',
					'activity_info' => '1',
				)
			),
			self::path( '/noptin/v1/email_logs/aggregate', $query + array( 'activity_not' => 'send' ) ),
		);
	}

	/**
	 * Describe both counts using the same literal boolean encoding as @wordpress/url.
	 *
	 * @param string $unique Unique-recipient result alias.
	 * @param string $total Total-event result alias.
	 * @return array Aggregate query.
	 */
	private static function email_aggregate( $unique, $total ) {
		return array(
			'email' => array(
				array(
					'function' => 'COUNT',
					'distinct' => 'true',
					'as'       => $unique,
				),
				array(
					'function' => 'COUNT',
					'as'       => $total,
				),
			),
		);
	}

	/**
	 * Match the frontend's exclusive cutoffs for complete days in the WordPress timezone.
	 *
	 * @param array $range Calendar-date boundaries.
	 * @return array Stable UTC timestamps for request cache keys.
	 */
	private static function date_filters( $range ) {
		$after  = new \DateTimeImmutable( $range['start'] . ' 00:00:00', wp_timezone() );
		$before = new \DateTimeImmutable( $range['end'] . ' 23:59:59', wp_timezone() );
		return array(
			'date_created_after'  => gmdate( 'Y-m-d\TH:i:s.000\Z', $after->getTimestamp() - 1 ),
			'date_created_before' => gmdate( 'Y-m-d\TH:i:s.000\Z', $before->getTimestamp() + 1 ),
		);
	}

	/**
	 * Encode nested parameters like @wordpress/url; API Fetch normalizes their ordering.
	 *
	 * @param string $route REST route.
	 * @param array  $query Query parameters.
	 * @return string Request path without _locale, which API Fetch adds after preload lookup.
	 */
	private static function path( $route, $query ) {
		return $route . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}
}
