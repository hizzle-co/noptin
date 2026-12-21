<?php

namespace Hizzle\Noptin\Admin;

defined( 'ABSPATH' ) || exit;

/** Read-only, administrator-requested support snapshots. Never persist an export. */
class Support_Export {
	/** Maximum rows per diagnostic section; truncation is always reported. */
	const ROW_LIMIT = 10000;

	/** @var array Errors and omissions encountered while collecting a snapshot. */
	private $warnings = array();

	/** Register authenticated search and download handlers. */
	public static function add_hooks() {
		add_action( 'wp_ajax_noptin_support_export_search', array( __CLASS__, 'search' ) );
		add_action( 'admin_post_noptin_support_export', array( __CLASS__, 'download' ) );
	}

	/** @return bool Whether this account may export personal and diagnostic data. */
	public static function can_export() {
		return current_user_can( 'manage_options' ) && current_user_can( get_noptin_capability() );
	}

	/** @return array Download configuration without any subscriber data. */
	public static function get_form_config() {
		if ( ! self::can_export() ) {
			return array();
		}
		$types = array();
		foreach ( \Hizzle\Noptin\Emails\Main::get_email_types() as $type => $definition ) {
			// Trash is a status view, not a stored campaign type. Trashed records remain searchable by type.
			if ( 'trash' === $type ) {
				continue;
			}
			$types[] = array(
				'id'    => $type,
				'label' => $definition->plural_label ?: $definition->label,
			);
		}
		return array(
			'url'            => admin_url( 'admin-post.php' ),
			'nonce'          => wp_create_nonce( 'noptin-support-export' ),
			'campaign_types' => $types,
		);
	}

	/** Verify both the administrator capability and the request nonce. */
	private static function authorize() {
		if ( ! self::can_export() ) {
			wp_die( 'You do not have permission to export support data.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'noptin-support-export', '_wpnonce' );
	}

	/** Search a bounded page of saved campaigns or root workflows. */
	public static function search() {
		self::authorize();
		global $wpdb;
		$type = isset( $_POST['type'] ) && is_string( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$term = isset( $_POST['search'] ) && is_string( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
		$like = '%' . $wpdb->esc_like( $term ) . '%';
		if ( 'automation_rules' === $type ) {
			$table = self::table( 'automation_rules' );
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, workflow_name AS label FROM %i WHERE parent_id = 0 AND (workflow_name LIKE %s OR id = %d) ORDER BY id DESC LIMIT 30', $table, $like, absint( $term ) ), ARRAY_A );
		} elseif ( isset( \Hizzle\Noptin\Emails\Main::get_email_types()[ $type ] ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID AS id, p.post_title AS label FROM %i p WHERE p.post_type = 'noptin-campaign' AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = 'campaign_type' AND m.meta_value = %s) AND (p.post_title LIKE %s OR p.ID = %d) ORDER BY p.ID DESC LIMIT 30", $wpdb->posts, $wpdb->postmeta, $type, $like, absint( $term ) ), ARRAY_A );
		} else {
			wp_send_json_error( array( 'message' => 'Unknown campaign type.' ), 400 );
		}
		if ( $wpdb->last_error ) {
			wp_send_json_error( array( 'message' => 'Could not load choices. Please try again.' ), 500 );
		}
		wp_send_json_success( $rows );
	}

	/** Download an attachment directly from a POST, without exposing addresses in a URL. */
	public static function download() {
		self::authorize();
		$request = isset( $_POST['selection'] ) && is_string( $_POST['selection'] ) ? json_decode( wp_unslash( $_POST['selection'] ), true ) : null;
		$result  = ( new self() )->build( $request );
		if ( is_wp_error( $result ) ) {
			wp_die(
				esc_html( $result->get_error_message() ),
				'',
				array(
					'response'  => 400,
					'back_link' => true,
				)
			);
		}
		$json = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( false === $json ) {
			wp_die( 'Could not encode the support export.', '', array( 'response' => 500 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="noptin-support-' . gmdate( 'Ymd-His' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON attachment, not HTML.
		exit;
	}

	/**
	 * Build a snapshot without initializing campaigns, evaluating templates, or running jobs.
	 *
	 * @param mixed $selection User-supplied emails, campaign IDs, and root rule IDs.
	 * @return array|\WP_Error Snapshot or a validation error.
	 */
	public function build( $selection ) {
		if ( ! self::can_export() ) {
			return new \WP_Error( 'forbidden', 'You do not have permission to export support data.' );
		}
		$this->warnings = array();
		if ( ! is_array( $selection ) || ! is_string( $selection['emails'] ?? '' ) ) {
			return new \WP_Error( 'invalid_selection', 'Enter email addresses or select campaigns or automation rules.' );
		}
		$emails = array();
		foreach ( preg_split( '/[,\r\n]+/', $selection['emails'] ?? '' ) as $email ) {
			$email = trim( $email );
			if ( '' === $email ) {
				continue;
			}
			if ( ! is_email( $email ) ) {
				return new \WP_Error( 'invalid_email', 'Check the email addresses. Separate each address with a comma.' );
			}
			$emails[] = strtolower( $email );
		}
		$emails    = array_values( array_unique( $emails ) );
		$campaigns = self::ids( $selection['campaigns'] ?? array() );
		$rules     = self::ids( $selection['automation_rules'] ?? array() );
		if ( is_wp_error( $campaigns ) || is_wp_error( $rules ) || count( $emails ) > 50 || count( $campaigns ) + count( $rules ) > 100 ) {
			return new \WP_Error( 'invalid_selection', 'Choose up to 50 email addresses and 100 campaigns or automation rules per export.' );
		}
		if ( ! $emails && ! $campaigns && ! $rules ) {
			return new \WP_Error( 'empty_selection', 'Enter an email address or select a campaign or automation rule.' );
		}
		$report = array(
			'format'           => 'noptin-support',
			'version'          => 1,
			'generated_at_utc' => gmdate( 'c' ),
			'selection'        => array(
				'emails'           => $emails,
				'campaigns'        => $campaigns,
				'automation_rules' => $rules,
			),
			'row_limit_per_section' => self::ROW_LIMIT,
			'environment'      => $this->environment(),
			'addresses'        => array(),
			'campaigns'        => array(),
			'automation_rules' => array(),
		);
		foreach ( $emails as $email ) {
			$report['addresses'][] = $this->address( $email );
		}
		// Include children of sequences as well as explicitly selected campaigns.
		$queue = $campaigns;
		$seen  = array();
		while ( $queue && count( $seen ) < self::ROW_LIMIT ) {
			$id = array_shift( $queue );
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$post        = get_post( $id );
			if ( ! $post || 'noptin-campaign' !== $post->post_type ) {
				$this->warnings[] = "Campaign $id is missing or is not a Noptin campaign.";
				continue;
			}
			$report['campaigns'][] = $this->campaign( $post, $emails );
			global $wpdb;
			$children = $this->rows( 'campaign_children_' . $id, $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'noptin-campaign' AND post_parent = %d ORDER BY ID", $wpdb->posts, $id ) );
			$queue    = array_merge( $queue, array_map( 'intval', array_column( $children, 'ID' ) ) );
		}
		if ( $queue ) {
			$this->warnings[] = 'Campaign tree truncated.';
		}
		$report['automation_rules'] = $this->workflows( $rules );
		$subscriber_ids             = array();
		foreach ( $report['addresses'] as $address ) {
			$subscriber_ids = array_merge( $subscriber_ids, array_map( 'intval', array_column( $address['subscribers'], 'id' ) ) );
		}
		$report['tasks']    = $this->tasks( $emails, array_map( 'intval', array_column( $report['automation_rules'], 'id' ) ), $subscriber_ids );
		$report['runtime']  = $this->runtime( in_array( 'newsletter', array_column( $report['campaigns'], 'type' ), true ) );
		$report['warnings'] = $this->warnings;
		return self::scrub( $report );
	}

	/**
	 * Validate IDs instead of silently converting malformed selections into other records.
	 * @param mixed $values Selected IDs.
	 * @return array|\WP_Error Unique positive IDs.
	 */
	private static function ids( $values ) {
		if ( ! is_array( $values ) ) {
			return new \WP_Error( 'invalid_ids' );
		}
		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $value ) ) {
				return new \WP_Error( 'invalid_ids' );
			}
		}
		return array_values( array_unique( array_map( 'intval', $values ) ) );
	}

	/** @param string $collection Registered collection. @return string Database table. */
	private static function table( $collection ) {
		return noptin()->db()->get( 0, $collection )->get_collection()->get_db_table_name();
	}

	/**
	 * Read bounded raw rows and explicitly record failures and truncation.
	 * @param string $section Diagnostic section.
	 * @param string $sql Prepared SELECT without LIMIT.
	 * @param int $limit Maximum rows.
	 * @param bool $warn Whether a deliberate sample limit should be reported as truncation.
	 * @return array Rows with stored JSON decoded.
	 */
	private function rows( $section, $sql, $limit = self::ROW_LIMIT, $warn = true ) {
		global $wpdb;
		$rows = $wpdb->get_results( $sql . ' LIMIT ' . ( $limit + 1 ), ARRAY_A );
		if ( $wpdb->last_error ) {
			$this->warnings[] = "$section could not be read from the database.";
			return array();
		}
		if ( count( $rows ) > $limit ) {
			if ( $warn ) {
				$this->warnings[] = "$section truncated at $limit rows.";
			}
			array_pop( $rows );
		}
		foreach ( $rows as &$row ) {
			foreach ( $row as &$value ) {
				if ( is_string( $value ) && in_array( substr( ltrim( $value ), 0, 1 ), array( '{', '[' ), true ) ) {
					$decoded = json_decode( $value, true );
					if ( JSON_ERROR_NONE === json_last_error() ) {
						$value = $decoded;
					}
				}
			}
		}
		return $rows;
	}

	/**
	 * Inspect operational health without calling lock helpers that reclaim expired locks.
	 * @param bool $include_bulk Whether a newsletter was selected.
	 * @return array Runner health, lock snapshots, and recent bulk cron tasks.
	 */
	private function runtime( $include_bulk ) {
		global $wpdb;
		$table     = self::table( 'tasks' );
		$attention = \Hizzle\Noptin\Dashboard\Automation_Attention::get();
		if ( is_wp_error( $attention ) ) {
			$this->warnings[] = $attention->get_error_message();
			$attention        = array( 'error' => $attention->get_error_code() );
		}
		$names     = array( \Hizzle\Noptin\Emails\Bulk\Main::LOCK_KEY, 'noptin_run_tasks_process_lock' );
		$lock_rows = $this->rows( 'lock_options', $wpdb->prepare( "SELECT option_name, option_value FROM %i WHERE option_name IN (%s, %s, '_transient_doing_cron', '_transient_timeout_doing_cron') OR (option_name LIKE %s AND (option_name LIKE %s OR option_name LIKE %s)) ORDER BY option_name", $wpdb->options, $names[0], $names[1], '%' . $wpdb->esc_like( 'noptin' ) . '%', '%' . $wpdb->esc_like( 'lock' ) . '%', '%' . $wpdb->esc_like( 'running' ) . '%' ) );
		$locks     = array();
		foreach ( $lock_rows as $row ) {
			$value = $row['option_value'];
			if ( is_string( $value ) && is_serialized( $value ) ) {
				$value = unserialize( $value, array( 'allowed_classes' => false ) );
			}
			$locks[ $row['option_name'] ] = array( 'database_value' => $value );
			if ( is_array( $value ) && isset( $value['expires'] ) ) {
				$locks[ $row['option_name'] ]['expired'] = (int) $value['expires'] <= time();
			}
		}
		foreach ( $names as $name ) {
			$locks[ $name ]['database_exists'] = isset( $locks[ $name ] );
			$locks[ $name ]['effective_value'] = get_option( $name, null );
		}
		$cached_cron = wp_cache_get( 'doing_cron', 'transient', false, $cache_found );
		$result      = array(
			'automation_attention' => $attention,
			'locks'                => $locks,
			'cron_cache'           => array(
				'external_object_cache' => wp_using_ext_object_cache(),
				'doing_cron_found'      => $cache_found,
				'doing_cron'            => $cached_cron,
			),
			'task_counts'          => $this->rows( 'task_counts', "SELECT hook, status, COUNT(*) AS total, MIN(date_scheduled) AS earliest_scheduled, MAX(date_modified) AS latest_modified FROM `$table` GROUP BY hook, status ORDER BY hook, status" ),
			'sending_limits'       => array(
				'max_emails_per_period'  => noptin_max_emails_per_period(),
				'rolling_period_seconds' => noptin_get_email_sending_rolling_period(),
				'sent_this_period'       => noptin_emails_sent_this_period(),
				'limit_reached'          => noptin_email_sending_limit_reached(),
			),
			'debug_log'            => get_option( 'noptin_logged_messages', array() ),
			'bulk_tasks'           => array(),
		);
		if ( $include_bulk ) {
			foreach ( array( \Hizzle\Noptin\Emails\Bulk\Main::TASK_HOOK, \Hizzle\Noptin\Emails\Bulk\Main::HEALTH_CHECK_HOOK ) as $hook ) {
				$result['bulk_tasks'][ $hook ] = $this->rows( $hook, $wpdb->prepare( 'SELECT * FROM %i WHERE hook = %s ORDER BY date_created DESC, id DESC', $table, $hook ), 5, false );
			}
		}
		return $result;
	}

	/** @return array Versions, relevant settings and runner state, without network checks. */
	private function environment() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array();
		foreach ( get_plugins() as $file => $plugin ) {
			if ( is_plugin_active( $file ) || is_plugin_active_for_network( $file ) ) {
				$plugins[ $file ] = array(
					'name'    => $plugin['Name'],
					'version' => $plugin['Version'],
				);
			}
		}
		$cron = array();
		foreach ( _get_cron_array() ?: array() as $timestamp => $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				if ( false !== strpos( $hook, 'noptin' ) ) {
					foreach ( $events as $event ) {
						// Arguments distinguish campaigns that share the same scheduling hook.
						$cron[] = array(
							'hook'          => $hook,
							'timestamp_utc' => $timestamp,
							'schedule'      => $event['schedule'],
							'interval'      => $event['interval'] ?? null,
							'args'          => $event['args'] ?? array(),
						);
					}
				}
			}
		}
		return array(
			'site_url'               => site_url(),
			'wordpress'              => get_bloginfo( 'version' ),
			'noptin'                 => noptin()->version,
			'php'                    => PHP_VERSION,
			'php_memory_limit'       => ini_get( 'memory_limit' ),
			'php_max_execution_time' => ini_get( 'max_execution_time' ),
			'timezone'               => wp_timezone_string(),
			'utc_offset'             => get_option( 'gmt_offset' ),
			'multisite'              => is_multisite(),
			'blog_id'                => get_current_blog_id(),
			'disable_wp_cron'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate_wp_cron'      => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'plugins'                => $plugins,
			'registered_senders'     => array_keys( \Hizzle\Noptin\Emails\Bulk\Main::$senders ),
			'noptin_cron'            => $cron,
			'noptin_options'         => get_option( 'noptin_options', array() ),
			'noptin_helper_data'     => get_option( 'noptin_helper_data', array() ),
			'database_version'       => get_option( 'noptin_db_version' ),
			'missing_tables'         => get_option( 'noptin_schema_missing_tables', array() ),
			'subscriber_fields'      => get_noptin_custom_fields(),
		);
	}

	/** @param string $email Exact supplied address. @return array Address diagnostics. */
	private function address( $email ) {
		global $wpdb;
		$subscribers = $this->rows( 'subscribers', $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id', self::table( 'subscribers' ), $email ) );
		foreach ( $subscribers as &$subscriber ) {
			// Current diagnostics use the dedicated email and task logs, not retained legacy history.
			unset( $subscriber['activity'] );
			$subscriber['meta'] = get_noptin_subscriber_meta( $subscriber['id'] );
		}
		$users = $this->rows( 'users', $wpdb->prepare( 'SELECT ID, user_email, user_registered, user_status FROM %i WHERE user_email = %s ORDER BY ID', $wpdb->users, $email ) );
		foreach ( $users as &$user ) {
			$user['roles']       = get_userdata( $user['ID'] )->roles;
			$user['noptin_meta'] = array();
			foreach ( get_user_meta( $user['ID'] ) as $key => $values ) {
				if ( 0 === strpos( $key, 'noptin_' ) ) {
					$user['noptin_meta'][ $key ] = array_map( 'maybe_unserialize', $values );
				}
			}
			$user['unsubscribe_meta_exists'] = metadata_exists( 'user', $user['ID'], 'noptin_unsubscribed' );
			$user['noptin_unsubscribed']     = get_user_meta( $user['ID'], 'noptin_unsubscribed', true );
		}

		return array(
			'email'                 => $email,
			'subscribers'           => $subscribers,
			'users'                 => $users,
			'is_email_unsubscribed' => noptin_is_email_unsubscribed( $email ),
			'email_logs'            => $this->rows( 'email_logs_' . $email, $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id DESC', self::table( 'email_logs' ), $email ) ),
		);
	}

	/** @param \WP_Post $post Selected campaign. @param array $emails Addresses. @return array Stored campaign snapshot. */
	private function campaign( $post, $emails ) {
		$meta = get_post_meta( $post->ID );
		foreach ( $meta as &$values ) {
			$values = array_map( 'maybe_unserialize', $values );
		}
		$data      = $meta['campaign_data'][0] ?? null;
		$is_legacy = ! is_array( $data ) && ! is_object( $data );
		if ( $is_legacy ) {
			$data = array();
			foreach ( $meta as $key => $values ) {
				if ( ! in_array( $key, array( 'campaign_type', '_edit_lock', 'automation_type', 'campaign_data' ), true ) ) {
					$data[ 'noptin_sends_after' === $key ? 'sends_after' : ( 'noptin_sends_after_unit' === $key ? 'sends_after_unit' : $key ) ] = $values[0] ?? null;
				}
			}
		}
		$checks = array();
		foreach ( $emails as $email ) {
			$checks[ $email ] = array( 'previous_successful_send' => noptin_email_campaign_sent_to( $post->ID, $email ) );
		}
		return array(
			'id'                => $post->ID,
			'name'              => $post->post_title,
			'type'              => get_post_meta( $post->ID, 'campaign_type', true ),
			'status'            => $post->post_status,
			'parent_id'         => $post->post_parent,
			'menu_order'        => $post->menu_order,
			'date_created'      => $post->post_date,
			'date_created_gmt'  => $post->post_date_gmt,
			'date_modified_gmt' => $post->post_modified_gmt,
			'is_legacy'         => $is_legacy,
			'options'           => $data,
			'meta'              => $meta,
			'address_checks'    => $checks,
		);
	}

	/** @param array $ids Selected workflow roots. @return array Roots and all persisted descendants. */
	private function workflows( $ids ) {
		global $wpdb;
		$found    = array();
		$expanded = array();
		$table    = self::table( 'automation_rules' );
		while ( $ids && count( $found ) < self::ROW_LIMIT ) {
			// A discovered child still needs its own descendants queried on the next pass.
			$ids = array_values( array_diff( $ids, array_keys( $expanded ) ) );
			if ( ! $ids ) {
				break;
			}
			$expanded += array_fill_keys( $ids, true );
			$list      = implode( ',', array_map( 'intval', $ids ) );
			$rows      = $this->rows( 'automation_rules', "SELECT * FROM `$table` WHERE id IN ($list) OR parent_id IN ($list) ORDER BY id" );
			foreach ( $ids as $id ) {
				if ( ! in_array( $id, array_map( 'intval', array_column( $rows, 'id' ) ), true ) ) {
					$this->warnings[] = "Automation rule $id is missing.";
				}
			}
			$ids = array();
			foreach ( $rows as $row ) {
				if ( ! isset( $found[ $row['id'] ] ) ) {
					$found[ $row['id'] ] = $row;
					$ids[]               = (int) $row['id'];
				}
			}
		}
		if ( $ids ) {
			$this->warnings[] = 'Automation tree truncated.';
		}
		return array_slice( array_values( $found ), 0, self::ROW_LIMIT );
	}

	/** @param array $emails Exact addresses. @param array $rule_ids Selected workflow IDs. @param array $subscriber_ids Matching subscriber IDs. @return array Matching tasks and ancestry. */
	private function tasks( $emails, $rule_ids, $subscriber_ids ) {
		global $wpdb;
		$table = self::table( 'tasks' );
		$where = array();
		foreach ( $emails as $email ) {
			$like    = '%' . $wpdb->esc_like( $email ) . '%';
			$where[] = $wpdb->prepare( '(subject = %s OR lookup_key = %s OR LOWER(args) LIKE %s OR LOWER(metadata) LIKE %s)', $email, $email, $like, $like );
		}
		foreach ( $subscriber_ids as $id ) {
			$where[] = $wpdb->prepare( '(args REGEXP %s AND args REGEXP %s)', '"type"[[:space:]]*:[[:space:]]*"subscribers"', '"item"[[:space:]]*:[[:space:]]*"?' . $id . '"?([,}[:space:]])' );
		}
		if ( $rule_ids ) {
			$list    = implode( ',', array_map( 'intval', $rule_ids ) );
			$where[] = "(hook IN ('noptin_run_automation_rule', '" . esc_sql( \Hizzle\Noptin\Tasks\Run_History::HOOK ) . "') AND primary_id IN ($list))";
		}
		if ( ! $where ) {
			return array();
		}
		$rows  = $this->rows( 'tasks', "SELECT * FROM `$table` WHERE " . implode( ' OR ', $where ) . ' ORDER BY id DESC' );
		$found = array();
		foreach ( $rows as $row ) {
			// LIKE only narrows candidates; a substring must never attach another address's tasks.
			$matches = in_array( (int) $row['primary_id'], $rule_ids, true ) && in_array( $row['hook'], array( 'noptin_run_automation_rule', \Hizzle\Noptin\Tasks\Run_History::HOOK ), true );
			foreach ( $emails as $email ) {
				$matches = $matches || self::contains_email( $row, $email );
			}
			foreach ( (array) ( $row['args']['provided_collections'] ?? array() ) as $provided ) {
				if ( is_array( $provided ) && 'subscribers' === ( $provided['type'] ?? '' ) && is_scalar( $provided['item'] ?? null ) ) {
					$matches = $matches || in_array( (int) $provided['item'], $subscriber_ids, true );
				}
			}
			if ( $matches ) {
				$found[ $row['id'] ] = $row;
			}
		}
		$checked = array();
		do {
			$missing = array();
			foreach ( $found as $row ) {
				foreach ( array( 'parent_id', 'history_parent_id', 'retry_of' ) as $key ) {
					$id = (int) ( $row[ $key ] ?? 0 );
					if ( $id && ! isset( $checked[ $id ] ) && ! isset( $found[ $id ] ) ) {
						$missing[ $id ] = $id;
					}
				}
			}
			foreach ( array_chunk( $missing, 200 ) as $batch ) {
				$list = implode( ',', $batch );
				foreach ( $this->rows( 'task_ancestry', "SELECT * FROM `$table` WHERE id IN ($list) ORDER BY id" ) as $row ) {
					$found[ $row['id'] ] = $row;
				}
				$checked += array_fill_keys( $batch, true );
			}
		} while ( $missing && count( $found ) < self::ROW_LIMIT );
		if ( $missing && count( $found ) >= self::ROW_LIMIT ) {
			$this->warnings[] = 'Task ancestry truncated.';
			$found            = array_slice( $found, 0, self::ROW_LIMIT, true );
		}
		return array_values( $found );
	}

	/**
	 * @param mixed $value Stored task data.
	 * @param string $email Full address.
	 * @return bool Exact address occurrence.
	 */
	private static function contains_email( $value, $email ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( self::contains_email( (string) $key, $email ) || self::contains_email( $item, $email ) ) {
					return true;
				}
			}
			return false;
		}

		return is_string( $value ) && (bool) preg_match( '/(?<![a-z0-9.!#$%&\'*+\/=?^_`{|}~-])' . preg_quote( $email, '/' ) . '(?![a-z0-9_@-]|\.[a-z0-9])/i', $value );
	}

	/**
	 * Remove credentials and message payloads recursively, including stored JSON and serialized settings.
	 * @param mixed $value Export value.
	 * @param int $depth Recursion guard for extension-supplied data.
	 * @param bool $in_logs Whether message values represent execution log entries.
	 * @return mixed Sanitized value.
	 */
	public static function scrub( $value, $depth = 0, $in_logs = false ) {

		// Prevents the function from processing indefinitely nested data or circular references.
		if ( $depth > 40 ) {
			return '[omitted: nesting limit]';
		}

		if ( is_object( $value ) ) {
			$value = (array) $value;
		}

		if ( is_string( $value ) ) {

			// Attempt to decode JSON and PHP-serialized strings.
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				return self::scrub( $decoded, $depth + 1, $in_logs );
			}

			// Safely unserialize PHP strings.
			if ( is_serialized( $value ) ) {
				// Never instantiate objects embedded in diagnostic task arguments.
				return self::scrub( unserialize( $value, array( 'allowed_classes' => false ) ), $depth + 1, $in_logs );
			}

			// https://admin:password@example.com becomes https://[redacted]@example.com
			$value = preg_replace( '/(https?:\/\/)[^\s\/@]+:[^\s\/@]+@/i', '$1[redacted]@', $value );

			// https://example.com?token=abc123 becomes https://example.com?token=[redacted]
			$value = preg_replace( '/([?&](?:[^=&\s]*(?:token|secret|password|api_key|nonce|license_key|signature)[^=&\s]*)=)[^&\s"<>]*/i', '$1[redacted]', $value );

			// Bearer abc123 becomes Bearer [redacted]
			return preg_replace( '/\b(Bearer|Basic)\s+[a-z0-9+\/_.=\-]+/i', '$1 [redacted]', $value );
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $key => &$item ) {
			// Normalize keys so that API-Key, api_key, and API KEY are treated similarly.
			$normalized = strtolower( str_replace( array( '-', ' ' ), '_', (string) $key ) );

			// Remove sensitive array values.
			if ( preg_match( '/pass(word|wd)?|secret|token|nonce|api_?key|authorization|credential|license_?key|confirm_?key|private_?key|session|cookie/i', $normalized ) ) {
				$item = '[redacted]';

				// Remove potentially large or private content, including email bodies, HTML, attachments, headers, custom CSS, and preview text.
			} elseif ( ! in_array( $normalized, array( 'content_type', 'content_format' ), true ) && ! ( $in_logs && 'message' === $normalized ) && preg_match( '/^(post_content|content(?:_.*)?|email_(?:body|content|message)|body|html|blocks|message|attachments?|custom_css|headers|footer_text|preview_text|heading)$/', $normalized ) ) {
				$item = '[omitted: message content]';
			} else {
				$item = self::scrub( $item, $depth + 1, $in_logs || 'logs' === $normalized );
			}
		}

		return $value;
	}
}
