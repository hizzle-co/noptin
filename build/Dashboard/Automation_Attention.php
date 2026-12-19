<?php

namespace Hizzle\Noptin\Dashboard;

defined( 'ABSPATH' ) || exit;

/** Read-only warnings about unresolved automation runs, without executing or modifying tasks. */
class Automation_Attention {
	/**
	 * Keep dashboard summaries behind both task-log and automation-history permissions.
	 *
	 * @return bool Whether the current user can inspect these runs.
	 */
	public static function can_read() {
		$collection = \Hizzle\Noptin\Tasks\Main::get( 0 )->get_collection();
		return current_user_can_manage_noptin()
			&& current_user_can( $collection->capabilities['read'] ?? $collection->capabillity )
			&& current_user_can( get_noptin_collection_capability( 'automation_rules' ) );
	}

	/**
	 * Group compact task states before limiting so repeated steps do not hide other affected runs.
	 *
	 * @return array|\WP_Error At most three runs and an indication of additional affected runs.
	 */
	public static function get() {
		global $wpdb;
		// Check here so future consumers cannot expose task summaries without history access.
		if ( ! self::can_read() ) {
			return array(
				'items'    => array(),
				'has_more' => false,
			);
		}
		// Operational warnings are independent of the dashboard's selected reporting period.
		$now     = time();
		$table   = $wpdb->prefix . 'noptin_tasks';
		$timeout = (int) apply_filters( 'noptin_tasks_failure_period', 300 );
		// Warn after two minutes overdue to avoid flagging brief queue or cron delays.
		// Retries of root tasks and their descendants belong to the original root run too.
		$scope       = 'COALESCE(parent.retry_of, task.parent_id, task.retry_of, task.id)';
		$retry_scope = 'COALESCE(retry_parent.retry_of, retry.parent_id, retry.retry_of, retry.id)';
		$rows        = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT root.id, root.primary_id, affected.running_stuck, affected.overdue
			FROM (
				SELECT $scope AS root_id,
					MAX(task.status = 'running' AND %d >= 0 AND task.date_modified < %s) AS running_stuck,
					MAX(task.status = 'pending' AND task.date_scheduled < %s) AS overdue,
					SUM(task.status IN ('running', 'pending', 'manual')) AS active_tasks,
					MAX(CASE WHEN task.status = 'failed' AND task.date_modified >= %s AND task.date_modified <= %s THEN task.date_modified END) AS failure_date,
					MAX(CASE WHEN task.status = 'running' THEN task.date_modified WHEN task.status = 'pending' THEN task.date_scheduled END) AS activity_date
				FROM %i task LEFT JOIN %i parent ON parent.id = task.parent_id
				WHERE task.hook = %s AND task.status IN ('failed', 'running', 'pending', 'manual')
				AND (task.status <> 'failed' OR NOT EXISTS (
					SELECT 1 FROM %i retry LEFT JOIN %i retry_parent ON retry_parent.id = retry.parent_id
					WHERE retry.hook = task.hook AND retry.status = 'complete'
					AND retry.retry_of = COALESCE(task.retry_of, task.id) AND $retry_scope = $scope
				))
				GROUP BY root_id
				HAVING running_stuck > 0 OR overdue > 0 OR (active_tasks = 0 AND failure_date IS NOT NULL)
			) affected INNER JOIN %i root ON root.id = affected.root_id
			WHERE root.hook = %s AND root.parent_id IS NULL AND root.retry_of IS NULL
			ORDER BY affected.running_stuck DESC, affected.overdue DESC,
				COALESCE(affected.activity_date, affected.failure_date) DESC, root.id DESC LIMIT 4",
				$timeout,
				noptin_get_query_date( $now - max( 0, $timeout ) ),
				noptin_get_query_date( $now - 2 * MINUTE_IN_SECONDS ),
				noptin_get_query_date( $now - 7 * DAY_IN_SECONDS ),
				noptin_get_query_date( $now ),
				$table,
				$table,
				\Hizzle\Noptin\Tasks\Run_History::HOOK,
				$table,
				$table,
				$table,
				\Hizzle\Noptin\Tasks\Run_History::HOOK
			)
		);
		if ( $wpdb->last_error ) {
			return new \WP_Error( 'automation_attention_failed', 'Could not check automation runs.', array( 'status' => 500 ) );
		}
		$names = array();
		$ids   = array_values( array_unique( array_filter( array_column( $rows, 'primary_id' ) ) ) );
		$rules = $ids ? noptin_get_automation_rules(
			array(
				'id'       => $ids,
				'per_page' => count( $ids ),
			)
		) : array();
		if ( is_wp_error( $rules ) ) {
			return $rules;
		}
		foreach ( $rules as $rule ) {
			$names[ $rule->get_id() ] = $rule->get_workflow_name();
		}
		$items = array();
		foreach ( array_slice( $rows, 0, 3 ) as $row ) {
			$items[] = array(
				'id'   => (int) $row->id,
				'name' => $names[ $row->primary_id ] ?? '',
				'kind' => $row->running_stuck ? 'running' : ( $row->overdue ? 'overdue' : 'failed' ),
				'url'  => add_query_arg(
					array(
						'page'          => 'noptin-automation-rules',
						'hizzlewp_path' => '/runs/' . (int) $row->primary_id . '/' . (int) $row->id,
					),
					admin_url( 'admin.php' )
				),
			);
		}
		return array(
			'items'    => $items,
			'has_more' => count( $rows ) > 3,
		);
	}
}
