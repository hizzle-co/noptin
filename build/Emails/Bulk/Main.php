<?php

/**
 * Contains the main bulk email sender class.
 *
 * @since   1.0.0
 */

namespace Hizzle\Noptin\Emails\Bulk;

defined( 'ABSPATH' ) || exit;

/**
 * The main bulk email sender class.
 */
class Main {

	/**
	 * The task hook.
	 */
	const TASK_HOOK              = 'noptin_send_bulk_emails';
	const TASK_INTERVAL          = 300; // Send every 5 minutes.
	const HEALTH_CHECK_HOOK      = 'noptin_send_bulk_emails_health_check';
	const HEALTH_CHECK_INTERVAL  = 600; // 10 minutes
	const FOREGROUND_AJAX_ACTION = 'noptin_send_bulk_emails_foreground';

	/**
	 * Locking constants
	 */
	const LOCK_KEY    = 'noptin_send_bulk_emails_process_lock';
	const LOCK_TTL    = 60; // seconds
	const MAX_RUNTIME = 20; // seconds

	/**
	 * @var Sender[] $senders
	 */
	public static $senders = array();

	/**
	 * @var int[]|string[] $next_recipients
	 */
	private static $next_recipients = array();

	/** @var string Token belonging to the lock acquired by this process. */
	private static $lock_token = '';

	/**
	 * Loads the class.
	 *
	 */
	public static function init() {
		// Init the email senders.
		add_action( 'noptin_init', array( __CLASS__, 'init_email_senders' ), 100 );

		// Send newsletter emails.
		add_action( 'noptin_newsletter_campaign_published', array( __CLASS__, 'send_newsletter_campaign' ) );
		add_action( 'noptin_email_campaign_resumed', array( __CLASS__, 'send_newsletter_campaign' ), 1000 );

		add_action( self::HEALTH_CHECK_HOOK, array( __CLASS__, 'send_pending' ) );
		add_action( self::TASK_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'noptin_tasks_cleanup', array( __CLASS__, 'cleanup_tasks' ) );
		add_action( 'wp_ajax_' . self::TASK_HOOK, array( __CLASS__, 'maybe_handle_via_ajax' ) );
		add_action( 'wp_ajax_nopriv_' . self::TASK_HOOK, array( __CLASS__, 'maybe_handle_via_ajax' ) );
		add_action( 'wp_ajax_' . self::FOREGROUND_AJAX_ACTION, array( __CLASS__, 'maybe_handle_in_foreground' ) );
	}

	/**
	 * Inits the email senders.
	 */
	public static function init_email_senders() {
		$senders = apply_filters(
			'noptin_bulk_email_senders',
			array()
		);

		foreach ( $senders as $sender => $class ) {
			if ( is_string( $class ) ) {
				$class = new $class();
			}

			self::$senders[ $sender ] = $class;
		}
	}

	/**
	 * Sends a newsletter campaign.
	 *
	 * @param \Hizzle\Noptin\Emails\Email $campaign The new campaign object.
	 */
	public static function send_newsletter_campaign( $campaign ) {

		$campaign = \Hizzle\Noptin\Emails\Email::from( $campaign );

		// Abort if the campaign is not ready to be sent.
		if ( 'newsletter' !== $campaign->type || ! $campaign->can_send() ) {
			return;
		}

		// Delete the last error.
		delete_post_meta( $campaign->id, '_bulk_email_last_error' );

		// Record entry into the sending queue once; resuming keeps the original start.
		add_post_meta( $campaign->id, '_noptin_sending_started', time(), true );

		// Log the campaign.
		log_noptin_message(
			sprintf(
				'Sending the campaign: "%s"',
				esc_html( $campaign->name )
			)
		);

		// Check if this is a mass mail.
		if ( ! $campaign->is_mass_mail() ) {
			$campaign->send();

			// Update status.
			return self::done_sending( $campaign );
		}

		// Send the campaign.
		if ( self::has_sender( $campaign->get_sender() ) ) {
			self::send_pending();
		} elseif ( has_action( 'noptin_send_email_via_' . $campaign->get_sender() ) ) {
			log_noptin_message(
				sprintf(
					'Forwarding the campaign to custom sender handler: %s',
					esc_html( $campaign->get_sender() )
				)
			);
			do_action( 'noptin_send_email_via_' . $campaign->get_sender(), $campaign, null );
		} else {
			noptin_pause_email_campaign(
				$campaign->id,
				sprintf( 'Unsupported sender: %s', esc_html( $campaign->get_sender() ) )
			);
		}
	}

	/**
	 * Checks if we have a given email sender.
	 */
	public static function has_sender( $sender ) {
		return self::$senders[ $sender ] ?? false;
	}

	/**
	 * Sends pending emails.
	 */
	public static function send_pending() {
		// Abort if sending is paused due to limits.
		if ( noptin_email_sending_limit_reached() ) {
			return self::on_sending_limit_reached();
		}

		// Create scheduled tasks if needed...
		// ... then trigger the sending task via AJAX as a backup.
		if ( self::check_scheduled_tasks() ) {
			if ( ! defined( 'NOPTIN_ENABLE_FOREGROUND_SENDING' ) || ! NOPTIN_ENABLE_FOREGROUND_SENDING ) {
				wp_remote_get(
					add_query_arg(
						array(
							'action'      => self::TASK_HOOK,
							'_ajax_nonce' => wp_create_nonce( self::TASK_HOOK ),
						),
						admin_url( 'admin-ajax.php' )
					),
					array(
						'timeout'   => 0.01,
						'blocking'  => false,
						'sslverify' => false,
						'cookies'   => $_COOKIE,
					)
				);
			} else {
				self::run();
			}
		}
	}

	/**
	 * Fires when the sending limit is reached.
	 *
	 * @return void|\WP_Error
	 */
	public static function on_sending_limit_reached() {
		// Log the event and clear scheduled tasks to pause sending.
		log_noptin_message( 'Email sending limit reached. Pausing sending until limit resets.' );
		$deleted = self::clear_scheduled_tasks();
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		// Create a health check task to resume sending later.
		$next_send_time = noptin_get_next_email_send_time();
		if ( empty( $next_send_time ) || $next_send_time <= time() ) {
			$next_send_time = time() + self::HEALTH_CHECK_INTERVAL;
		}

		create_noptin_background_task(
			array(
				'interval'       => self::HEALTH_CHECK_INTERVAL,
				'hook'           => self::HEALTH_CHECK_HOOK,
				'args'           => array(),
				// Set to a unique hash to ensure Noptin always schedules it.
				'args_hash'      => wp_generate_password( 20, false, false ) . time(),
				'date_scheduled' => $next_send_time,
			)
		);
	}

	/**
	 * Health check.
	 *
	 * @return bool false if no pending campaign exists, true otherwise.
	 */
	public static function check_scheduled_tasks() {

		// Check the next campaign.
		$next_campaign = self::prepare_pending_campaign();

		// No need to have a scheduled task if no campaigns.
		if ( ! $next_campaign ) {
			self::clear_scheduled_tasks();
			return false;
		}

		// Create the tasks.
		foreach ( array( self::TASK_HOOK, self::HEALTH_CHECK_HOOK ) as $hook ) {
			// Backwards compat. Remove old wp event.
			if ( wp_next_scheduled( $hook ) ) {
				wp_clear_scheduled_hook( $hook );
			}

			$task_count = \Hizzle\Noptin\Tasks\Main::query(
				array(
					'hook'   => $hook,
					'status' => 'pending',
				),
				'count'
			);

			if ( is_wp_error( $task_count ) ) {
				continue;
			}
			$task_count = (int) $task_count;

			// Only replace a duplicate group after all its old tasks are gone.
			if ( $task_count > 1 ) {
				$deleted = \Hizzle\Noptin\Tasks\Main::delete_scheduled_task( $hook, array(), -1 );
				if ( is_wp_error( $deleted ) ) {
					continue;
				}
				$task_count = 0;
			}

			// If we don't have a scheduled task, schedule one now.
			if ( 0 === $task_count ) {
				$interval = ( self::TASK_HOOK === $hook ) ? self::TASK_INTERVAL : self::HEALTH_CHECK_INTERVAL;
				create_noptin_background_task(
					array(
						'interval'       => $interval,
						'hook'           => $hook,
						'args'           => array(),
						// Set to a unique hash to ensure Noptin always schedules it.
						'args_hash'      => wp_generate_password( 20, false, false ) . time(),
						'date_scheduled' => time() + $interval,
					)
				);
			}
		}

		return true;
	}

	/**
	 * Clear both independent schedules even if one fails.
	 *
	 * @return true|\WP_Error
	 */
	public static function clear_scheduled_tasks() {
		$errors = new \WP_Error();
		foreach ( array( self::TASK_HOOK, self::HEALTH_CHECK_HOOK ) as $hook ) {
			$deleted = \Hizzle\Noptin\Tasks\Main::delete_scheduled_task( $hook, array(), -1 );
			if ( is_wp_error( $deleted ) ) {
				$errors->add( $hook, $deleted->get_error_message(), $deleted->get_error_data() );
			}
		}
		return $errors->has_errors() ? $errors : true;
	}

	/**
	 * Deletes completed bulk sender tasks after seven days.
	 */
	public static function cleanup_tasks() {
		$tasks = \Hizzle\Noptin\Tasks\Main::query(
			array(
				'hook'                 => array( self::TASK_HOOK, self::HEALTH_CHECK_HOOK ),
				'status'               => array( 'complete', 'canceled' ),
				'number'               => 20,
				'date_modified_before' => noptin_get_query_date( time() - WEEK_IN_SECONDS ),
			)
		);

		if ( is_wp_error( $tasks ) ) {
			return;
		}

		foreach ( $tasks as $task ) {
			$task->delete();
		}
	}

	/**
	 * Prepare the oldest sendable campaign, pausing invalid queue entries.
	 */
	public static function prepare_pending_campaign( $exclude = array() ) {
		$selection = self::get_pending_campaign_selection( $exclude );
		foreach ( $selection['errors'] as $id => $error ) {
			noptin_pause_email_campaign( $id, $error->get_error_message() );
		}
		return $selection['campaign'];
	}

	/**
	 * Inspect the sending queue without pausing campaigns or scheduling delivery.
	 *
	 * Polling and sending share ordering, exclusions, and sendability checks.
	 * The sending path alone applies the returned preparation errors.
	 *
	 * @param int[] $exclude Campaign IDs to skip.
	 * @return array{campaign: \Hizzle\Noptin\Emails\Email|false, errors: array<int, \WP_Error>}
	 */
	public static function get_pending_campaign_selection( $exclude = array() ) {
		$selection = array(
			'campaign' => false,
			'errors'   => array(),
		);
		do {
			$campaigns = get_posts(
				array(
					'post_type'      => 'noptin-campaign',
					'post_status'    => 'publish',
					'posts_per_page' => 5,
					'orderby'        => array(
						'date' => 'ASC',
						'ID'   => 'ASC',
					),
					'fields'         => 'ids',
					'exclude'        => $exclude,
					'meta_query'     => array(
						array(
							// Older REST metadata handlers may omit the default newsletter value.
							'relation' => 'OR',
							array(
								'key'   => 'campaign_type',
								'value' => 'newsletter',
							),
							array(
								'key'     => 'campaign_type',
								'compare' => 'NOT EXISTS',
							),
						),
						array(
							'key'     => 'completed',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => 'paused',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);

			foreach ( $campaigns as $campaign ) {
				$campaign = noptin_get_email_campaign_object( $campaign );
				if ( ! $campaign ) {
					continue;
				}
				$can_send = $campaign->can_send( true );

				if ( is_wp_error( $can_send ) ) {
					$selection['errors'][ $campaign->id ] = $can_send;
					continue;
				}

				// Check if the sender is supported.
				if ( ! self::has_sender( $campaign->get_sender() ) ) {
					$selection['errors'][ $campaign->id ] = new \WP_Error(
						'noptin_email_invalid_sender',
						sprintf(
							'The email sender "%s" is not supported.',
							esc_html( $campaign->get_sender() )
						)
					);
					continue;
				}

				if ( true === $can_send ) {
					$selection['campaign'] = $campaign;
					return $selection;
				}
			}

			$exclude = array_merge( $exclude, $campaigns );
		} while ( count( $campaigns ) === 5 );

		return $selection;
	}

	/**
	 * Checks if we have a pending campaign.
	 * @return \Hizzle\Noptin\Emails\Email|false
	 */
	public static function has_pending_campaign() {
		$offset      = 0;
		$batch_size  = 5;
		$found_valid = false;

		// We loop through a maximum of 30 campaigns to prevent timeouts.
		while ( $offset < 30 ) {
			$campaign_ids = get_posts(
				array(
					'post_type'      => 'noptin-campaign',
					'post_status'    => 'publish',
					'posts_per_page' => 5,
					'offset'         => $offset,
					'order'          => 'ASC', // Oldest first.
					'fields'         => 'ids',
					'meta_query'     => array(
						array(
							// Match the newsletter default used by campaign loading and REST.
							'relation' => 'OR',
							array(
								'key'   => 'campaign_type',
								'value' => 'newsletter',
							),
							array(
								'key'     => 'campaign_type',
								'compare' => 'NOT EXISTS',
							),
						),
						array(
							'key'     => 'completed',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => 'paused',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);

			// If no more campaigns are found in the database, exit.
			if ( empty( $campaign_ids ) ) {
				break;
			}

			foreach ( $campaign_ids as $id ) {
				$campaign = noptin_get_email_campaign_object( $id );

				if ( ! $campaign ) {
					continue;
				}

				$can_send = $campaign->can_send( true );

				// Handle WP_Error (e.g., campaign expired or configuration error).
				if ( is_wp_error( $can_send ) ) {
					noptin_pause_email_campaign(
						$campaign->id,
						$can_send->get_error_message()
					);
					continue;
				}

				// Check if the sender is supported by the system.
				if ( ! self::has_sender( $campaign->get_sender() ) ) {
					noptin_pause_email_campaign(
						$campaign->id,
						sprintf(
							'The email sender "%s" is not supported.',
							esc_html( $campaign->get_sender() )
						)
					);
					continue;
				}

				// If it passes all checks, return the campaign object.
				if ( true === $can_send ) {
					return $campaign;
				}
			}

			// Increment offset to fetch the next batch.
			$offset += $batch_size;
		}

		return false;
	}

	/**
	 * Runs a rescheduled batch process.
	 *
	 */
	public static function maybe_handle_via_ajax() {

		// Don't lock up other requests while processing.
		session_write_close();

		check_ajax_referer( self::TASK_HOOK );
		self::run();

		wp_die();
	}

	/**
	 * Runs a bulk-email batch requested by an administrator's browser.
	 *
	 * This uses the normal sender, but lets the browser request the next batch
	 * instead of dispatching another server-side loopback request.
	 */
	public static function maybe_handle_in_foreground() {
		check_ajax_referer( self::FOREGROUND_AJAX_ACTION );

		if ( ! current_user_can_manage_noptin_campaign_type( 'newsletter' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to send newsletters.' ), 403 );
		}

		if ( noptin_email_sending_limit_reached() ) {
			wp_send_json_success(
				array(
					'state'   => 'limited',
					'message' => 'Email sending is paused until the configured sending limit resets.',
				)
			);
		}

		$campaign = self::prepare_pending_campaign();
		if ( ! $campaign ) {
			wp_send_json_success(
				array(
					'state'   => 'complete',
					'message' => 'There are no pending newsletter campaigns.',
				)
			);
		}

		if ( ! $campaign->current_user_can_publish() ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to send the pending newsletter.' ), 403 );
		}

		if ( self::is_process_running() ) {
			wp_send_json_success(
				array(
					'state'   => 'busy',
					'message' => 'Another email-sending process is currently running. Retrying shortly.',
				)
			);
		}

		$campaign_id = $campaign->id;
		$sent_before = (int) get_post_meta( $campaign_id, '_noptin_sends', true );

		add_filter( 'noptin_bulk_email_dispatch_next', '__return_false' );
		try {
			self::run();
		} finally {
			remove_filter( 'noptin_bulk_email_dispatch_next', '__return_false' );
		}

		$sent_after    = (int) get_post_meta( $campaign_id, '_noptin_sends', true );
		$next_campaign = self::prepare_pending_campaign();
		$last_error    = get_post_meta( $campaign_id, '_bulk_email_last_error', true );

		wp_send_json_success(
			array(
				'state'      => $next_campaign ? 'pending' : 'complete',
				'campaignId' => $campaign_id,
				'campaign'   => $campaign->name,
				'processed'  => max( 0, $sent_after - $sent_before ),
				'totalSent'  => $sent_after,
				'hasPending' => (bool) $next_campaign,
				'wasPaused'  => '' !== get_post_meta( $campaign_id, 'paused', true ),
				'error'      => is_array( $last_error ) ? ( $last_error['message'] ?? '' ) : '',
				'message'    => $next_campaign
					? 'The current batch finished. Continuing with the next batch.'
					: 'All pending emails have finished sending.',
			)
		);
	}

	/**
	 * Runs the queue.
	 *
	 * Pass each queue item to the task handler, while remaining
	 * within server memory and time limit constraints.
	 */
	public static function run() {
		// If already running, bail.
		if ( ! self::acquire_lock() ) {
			return;
		}

		try {

			// Raise the memory limit.
			wp_raise_memory_limit();

			// Raise the time limit.
			noptin_raise_time_limit( self::MAX_RUNTIME + 10 );

			// Fetch the next campaign.
			$campaign = self::prepare_pending_campaign();

			if ( ! $campaign ) {
				log_noptin_message( 'No pending bulk email campaigns found. Exiting.' );
				return;
			}

			log_noptin_message(
				sprintf(
					'Processing bulk email campaign: "%s"',
					esc_html( $campaign->name )
				)
			);

			// Reset next recipients.
			self::$next_recipients = array();

			$start_time = time();
			$processed  = 0;

			// Run the queue.
			do {

				// Send the campaign to the next recipient.
				// Abort if the campaign is invalid or no recipient.
				if ( ! self::send_campaign( self::get_next_recipient( $campaign ), $campaign ) ) {
					log_noptin_message(
						'Skipping further processing for this campaign. Either no more recipients or an error occurred.'
					);
					break;
				}

				// Increment the processed tasks counter.
				++$processed;
			} while ( time() - $start_time < self::MAX_RUNTIME && ! noptin_memory_exceeded() );
		} catch ( \Throwable $t ) {

			// Log the error.
			if ( isset( $campaign ) && ! empty( $campaign ) ) {
				noptin_pause_email_campaign(
					$campaign->id,
					esc_html( $t->getMessage() ),
					10 * MINUTE_IN_SECONDS
				);
			}
		} finally {
			// Release the lock.
			self::release_lock();

			// Trigger sending of pending emails unless the caller will dispatch the next batch.
			/**
			 * Filters whether the bulk sender should dispatch another background request.
			 *
			 * @param bool $dispatch_next Whether to dispatch the next batch.
			 */
			if ( apply_filters( 'noptin_bulk_email_dispatch_next', true ) ) {
				self::send_pending();
			}
		}
	}

	/**
	 * Returns the next recipient.
	 *
	 * @param \Hizzle\Noptin\Emails\Email $campaign The campaign object.
	 * @return int|string
	 */
	protected static function get_next_recipient( $campaign ) {

		// Abort if no sendable campaign...
		if ( empty( $campaign ) || ! $campaign->can_send() ) {
			return false;
		}

		// ... or we've reached the max number of emails.
		if ( noptin_email_sending_limit_reached() ) {
			return false;
		}

		// Abort if no sender.
		$sender = self::has_sender( $campaign->get_sender() );

		if ( empty( $sender ) ) {
			return false;
		}

		// Fetch from cache.
		if ( ! empty( self::$next_recipients ) ) {
			return array_shift( self::$next_recipients );
		}

		// Retrieves the next recipients.
		self::$next_recipients = $sender->get_recipients( $campaign );

		// If we have no recipient, mark the campaign as completed.
		if ( empty( self::$next_recipients ) || ! is_array( self::$next_recipients ) ) {

			// Clean up.
			self::done_sending( $campaign );

			return false;
		}

		return array_shift( self::$next_recipients );
	}

	/**
	 * Sends the current campaign to the given recipient.
	 *
	 * @param int|string $recipient The task to process.
	 * @param \Hizzle\Noptin\Emails\Email $campaign The campaign object.
	 */
	private static function send_campaign( $recipient, $campaign ) {

		if ( empty( $recipient ) ) {
			return false;
		}

		// Prepare vars.
		$sender = self::has_sender( $campaign->get_sender() );

		if ( empty( $sender ) ) {
			return false;
		}

		// Send the email.
		try {
			$result = $sender->send( $campaign, $recipient );
		} catch ( \Throwable $t ) {

			// Log the error.
			noptin_pause_email_campaign(
				$campaign->id,
				sprintf(
					'Error sending email: %s',
					esc_html( $t->getMessage() )
				)
			);

			return false;
		} finally {
			// Record a completed send attempt, including failures, but not empty batches.
			update_post_meta( $campaign->id, '_noptin_last_activity', time() );
		}

		// Pause the campaign if there was an error.
		if ( false === $result ) {
			noptin_pause_email_campaign(
				$campaign->id,
				sprintf(
					'Error sending email: %s',
					esc_html( \Hizzle\Noptin\Emails\Main::get_phpmailer_last_error() )
				),
				10 * MINUTE_IN_SECONDS
			);
		}

		return $result;
	}

	/**
	 * Completes a campaign.
	 *
	 * @param \Hizzle\Noptin\Emails\Email $campaign The campaign object.
	 */
	private static function done_sending( $campaign ) {
		// Update status.
		update_post_meta( $campaign->id, 'completed', 1 );

		// Clean up.
		$sender = self::has_sender( $campaign->get_sender() );
		if ( empty( $sender ) || ! $campaign->is_mass_mail() ) {
			return;
		}

		$sender->done_sending( $campaign );

		// If this was a mass newsletter with a parent and no sends, delete it.
		$sends = get_post_meta( $campaign->id, '_noptin_sends', true );
		if ( empty( $sends ) && ! empty( $campaign->parent_id ) && 'newsletter' === $campaign->type && $campaign->is_mass_mail() ) {
			noptin_error_log(
				sprintf(
					'Deleting email "%s" as it had no sends.',
					esc_html( $campaign->name )
				)
			);
			$campaign->delete();
		}
	}

	/* ----------------------------------------
	 * Locking
	 * ------------------------------------- */

	/**
	 * Lock process
	 *
	 * Lock the process so that multiple instances can't run simultaneously.
	 */
	public static function acquire_lock() {
		if ( self::is_process_running() ) {
			return false;
		}

		$lock = array(
			'token'   => wp_generate_uuid4(),
			'expires' => time() + self::LOCK_TTL,
		);

		global $wpdb;
		// add_option() can upsert after a concurrent cache miss. A plain insert
		// lets the unique option_name index decide which sender owns the lease.
		$suppressed = $wpdb->suppress_errors();
		try {
			$inserted = $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => self::LOCK_KEY,
					'option_value' => maybe_serialize( $lock ),
					'autoload'     => 'no',
				),
				array( '%s', '%s', '%s' )
			);
		} finally {
			// Duplicate-key contention is expected; restore the caller's error policy.
			$wpdb->suppress_errors( $suppressed );
			self::clear_lock_cache();
		}

		if ( 1 !== $inserted ) {
			return false;
		}

		self::$lock_token = $lock['token'];
		return true;
	}

	/**
	 * Checks for a live sender, reclaiming invalid locks before recovery notices.
	 *
	 * @return bool Whether another sending process holds a live lock.
	 */
	public static function is_process_running() {
		// A cached null/false is still an existing option, so use a unique default.
		$missing = new \stdClass();
		$lock    = get_option( self::LOCK_KEY, $missing );

		if ( $missing !== $lock && ! self::is_valid_lock( $lock ) ) {
			self::delete_lock( $lock );
		}

		// Cleanup may have raced with a new sender; inspect its replacement too.
		return self::is_valid_lock( get_option( self::LOCK_KEY, null ) );
	}

	/**
	 * Recognizes a live sender lock in the current array format.
	 *
	 * @param mixed $lock Stored lock value.
	 * @return bool Whether the lock represents a current sending process.
	 */
	private static function is_valid_lock( $lock ) {
		if ( ! is_array( $lock ) || empty( $lock['token'] ) || ! is_string( $lock['token'] ) || ! isset( $lock['expires'] ) || ! is_int( $lock['expires'] ) ) {
			return false;
		}

		$now = time();
		return $lock['expires'] > $now && $lock['expires'] <= ( $now + self::LOCK_TTL );
	}

	/**
	 * Removes only the inspected lock value and refreshes WordPress option caches.
	 *
	 * @param mixed $lock Stored lock value to remove.
	 */
	private static function delete_lock( $lock ) {
		global $wpdb;

		// Another sender may replace an invalid/expired lock before this deletion.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK_KEY,
				'option_value' => (string) maybe_serialize( $lock ),
			),
			array( '%s', '%s' )
		);

		self::clear_lock_cache();
	}

	/** Refresh cached options after lock writes, including another sender's replacement. */
	private static function clear_lock_cache() {
		wp_cache_delete( self::LOCK_KEY, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Prepares data for the browser-driven recovery prompt.
	 *
	 * Only the oldest sendable campaign is checked. Newer campaigns may be
	 * legitimately waiting for it and must not be classified as stuck.
	 *
	 * @return array|false
	 */
	public static function get_foreground_recovery_data() {
		if ( noptin_email_sending_limit_reached() || self::is_process_running() ) {
			return false;
		}

		$selection = self::get_pending_campaign_selection();
		$campaign  = $selection['campaign'];
		if ( ! $campaign || ! $campaign->current_user_can_publish() ) {
			return false;
		}

		$stuck_after   = max( MINUTE_IN_SECONDS, (int) apply_filters( 'noptin_bulk_email_stuck_after', 30 * MINUTE_IN_SECONDS, $campaign ) );
		$last_activity = (int) get_post_meta( $campaign->id, '_noptin_last_activity', true );
		$started       = (int) get_post_meta( $campaign->id, '_noptin_sending_started', true );
		$total_sent    = (int) get_post_meta( $campaign->id, '_noptin_sends', true );

		// Legacy campaigns have no recorded queue-entry time.
		if ( ! $started ) {
			$started = (int) get_post_time( 'U', true, $campaign->id );
		}
		$never_sent_stuck = 0 === $total_sent && $started <= ( time() - $stuck_after );
		$last_progress    = $last_activity ?: $started;

		if ( $last_progress > ( time() - $stuck_after ) && ! $never_sent_stuck ) {
			return false;
		}

		$tasks_unhealthy = false;
		foreach ( array( self::TASK_HOOK, self::HEALTH_CHECK_HOOK ) as $hook ) {
			$task = \Hizzle\Noptin\Tasks\Main::get_next_scheduled_task( $hook );

			if ( ! $task || ! $task->get_date_scheduled() || $task->get_date_scheduled()->getTimestamp() <= ( time() - $stuck_after ) ) {
				$tasks_unhealthy = true;
				break;
			}
		}

		if ( ! $tasks_unhealthy && ! $never_sent_stuck ) {
			return false;
		}

		return array(
			'action'       => self::FOREGROUND_AJAX_ACTION,
			'nonce'        => wp_create_nonce( self::FOREGROUND_AJAX_ACTION ),
			'campaignId'   => $campaign->id,
			'campaign'     => $campaign->name,
			'totalSent'    => $total_sent,
			'lastActivity' => $last_activity,
			'lastActive'   => $last_activity
				? sprintf(
					/* translators: %s: Human-readable time since email sending last progressed. */
					__( '%s ago', 'newsletter-optin-box' ),
					human_time_diff( $last_activity, time() )
				)
				: 'no sending activity has been recorded',
		);
	}

	/**
	 * Unlock process
	 *
	 * Release this process's lock without removing a newer sender's lock.
	 */
	public static function release_lock() {
		$token = self::$lock_token;

		self::$lock_token = '';
		if ( '' === $token ) {
			return;
		}

		$lock = get_option( self::LOCK_KEY );
		if ( is_array( $lock ) && isset( $lock['token'] ) && $token === $lock['token'] ) {
			self::delete_lock( $lock );
		}
	}
}
