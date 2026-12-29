<?php
/**
 * Dashboard API.
 *
 * @since   1.0.0
 */

namespace Hizzle\Noptin\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Dashboard API Class.
 *
 * @since 1.0.0
 */
class Main {

	/**
	 * @var string hook suffix
	 */
	public static $hook_suffix;

	/**
	 * Class constructor.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'dashboard_menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
	}

	/**
	 * Add dashboard menu item.
	 */
	public static function dashboard_menu() {
		self::$hook_suffix = add_submenu_page(
			'noptin',
			__( 'Noptin Dashboard', 'newsletter-optin-box' ),
			__( 'Dashboard', 'newsletter-optin-box' ),
			get_noptin_capability(),
			'noptin',
			array( __CLASS__, 'render_dashboard_page' )
		);
	}

	/**
	 * Displays the dashboard page.
	 */
	public static function render_dashboard_page() {
		if ( ! current_user_can_manage_noptin() ) {
			return;
		}

		// Include the settings view.
		require_once plugin_dir_path( __FILE__ ) . 'view.php';
	}

	/**
	 * Enqueues scripts and styles.
	 *
	 * @param string $hook The current admin page.
	 */
	public static function enqueue_scripts( $hook ) {
		// Abort if not on the dashboard page.
		if ( self::$hook_suffix !== $hook || ! current_user_can_manage_noptin() ) {
			return;
		}

		// Enqueue the dashboard script.
		$config = include plugin_dir_path( __FILE__ ) . 'assets/js/dashboard.asset.php';
		wp_enqueue_script(
			'noptin-dashboard',
			plugin_dir_url( __FILE__ ) . 'assets/js/dashboard.js',
			$config['dependencies'],
			$config['version'],
			true
		);

		$plugins = array();

		if ( ! class_exists( '\Hizzle\Recaptcha\Main' ) ) {
			$plugins[] = array(
				'label' => 'Hizzle CAPTCHA',
				'info'  => __( 'Protects your subscription, contact, checkout, and registration forms from spammers.', 'newsletter-optin-box' ),
				'icon'  => 'lock',
				'url'   => network_admin_url( 'plugin-install.php?tab=plugin-information&plugin=hizzle-recaptcha&TB_iframe=true&width=772&height=600' ),
			);
		}

		if ( ! function_exists( 'hizzle_downloads' ) ) {
			$plugins[] = array(
				'label' => 'Hizzle Downloads',
				'info'  => __( 'Add downloadable files to your site and restrict access by user role or newsletter subscription status.', 'newsletter-optin-box' ),
				'icon'  => 'download',
				'url'   => network_admin_url( 'plugin-install.php?tab=plugin-information&plugin=hizzle-downloads&TB_iframe=true&width=772&height=600' ),
			);
		}

		$data = array(
			'config'              => \Hizzle\Noptin\Extensions\Catalog::config(),
			'brand'               => noptin()->white_label->get_details(),
			'subscriber_statuses' => noptin_get_subscriber_statuses(),
			'plugins'             => $plugins,
			'home_url'            => home_url(),
			'links'               => array(
				array(
					'text' => __( 'Prevent spam sign-ups.', 'newsletter-optin-box' ),
					'href' => noptin_get_guide_url( 'Dashboard', '/subscription-forms/preventing-spam-sign-ups/' ),
				),
				array(
					'text' => __( 'Set-up new post notifications.', 'newsletter-optin-box' ),
					'href' => noptin_get_guide_url( 'Dashboard', '/guide/sending-emails/new-post-notifications/' ),
				),
				array(
					'text' => __( 'Email sending limits.', 'newsletter-optin-box' ),
					'href' => noptin_get_guide_url( 'Dashboard', '/guide/sending-emails/email-sending-limits/' ),
				),
				array(
					'text' => __( 'How to fix emails not sending.', 'newsletter-optin-box' ),
					'href' => noptin_get_guide_url( 'Dashboard', '/guide/sending-emails/how-to-fix-emails-not-sending/' ),
				),
				array(
					'text' => __( 'Report a bug or request a feature', 'newsletter-optin-box' ),
					'href' => 'https://github.com/hizzle-co/noptin/issues/new/choose',
				),
			),
		);

		if ( isset( $_GET['noptin_email'] ) ) {
			$email = is_string( $_GET['noptin_email'] ) ? wp_unslash( $_GET['noptin_email'] ) : '';
			if ( ! is_email( $email ) ) {
				wp_die( 'Invalid email address.' );
			}
			$data['email'] = self::get_email_overview( $email );
		}

		$activity = isset( $_GET['noptin_activity'] ) && is_string( $_GET['noptin_activity'] )
			? sanitize_key( wp_unslash( $_GET['noptin_activity'] ) )
			: '';

		// If we have a campaign, add it to the data.
		if ( empty( $data['email'] ) && isset( $_GET['noptin_campaign'] ) && current_user_can( 'edit_post', $_GET['noptin_campaign'] ) ) {
			$campaign         = noptin_get_email_campaign_object( (int) $_GET['noptin_campaign'] );
			$data['campaign'] = array(
				'id'           => $campaign->id,
				'edit_url'     => $campaign->get_edit_url(),
				'preview_url'  => $campaign->get_preview_url(),
				'name'         => $campaign->name,
				// Fetch all children ids where post_parent is the campaign id.
				'children_ids' => wp_parse_id_list(
					\Hizzle\Noptin\Emails\Logs\Main::query(
						array(
							'parent_id' => $campaign->id,
							'fields'    => 'campaign_id',
						)
					)
				),
			);

			// Query the date range so that we can display the correct date range in the dashboard.
			$query = array(
				'campaign_id' => $campaign->id,
				'orderby'     => 'date_created',
				'fields'      => 'date_created',
				'per_page'    => 1,
			);

			if ( ! empty( $data['campaign']['children_ids'] ) ) {
				$query['campaign_id'] = array_merge( array( $query['campaign_id'] ), $data['campaign']['children_ids'] );
			}

			if ( $activity ) {
				$query['activity'] = $activity;
			}

			$date_last      = \Hizzle\Noptin\Emails\Logs\Main::query( $query );
			$query['order'] = 'ASC';
			$date_first     = \Hizzle\Noptin\Emails\Logs\Main::query( $query );

			if ( ! is_wp_error( $date_first ) && ! empty( $date_first ) ) {
				$date_first = gmdate( 'Y-m-d', strtotime( current( $date_first ) ) );
			}

			if ( empty( $date_first ) ) {
				$date_first = gmdate( 'Y-m-d' );
			}

			if ( ! is_wp_error( $date_last ) && ! empty( $date_last ) ) {
				$date_last = gmdate( 'Y-m-d', strtotime( current( $date_last ) ) );
			}

			if ( empty( $date_last ) ) {
				$date_last = gmdate( 'Y-m-d' );
			}

			// Calaulate the correct group by.
			// Calculate the correct group by based on date difference
			$first_timestamp = strtotime( $date_first );
			$last_timestamp  = strtotime( $date_last );
			$diff_in_seconds = $last_timestamp - $first_timestamp;
			$diff_in_hours   = $diff_in_seconds / HOUR_IN_SECONDS;
			$diff_in_days    = $diff_in_seconds / DAY_IN_SECONDS;

			if ( $diff_in_hours < 48 ) {
				$group_by = 'hour';
			} elseif ( $diff_in_days < 14 ) {
				$group_by = 'day';
			} elseif ( $diff_in_days < 60 ) {
				$group_by = 'week';
			} elseif ( $diff_in_days < 730 ) { // 2 years (approx)
				$group_by = 'month';
			} else {
				$group_by = 'year';
			}

			if ( ! empty( $date_first ) && ! empty( $date_last ) ) {
				$data['campaign']['date_range'] = array(
					'start'   => $date_first,
					'end'     => $date_last,
					'groupBy' => $group_by,
				);
			}
		}

		// An activity filter can apply across all campaigns, not only a selected campaign.
		if ( $activity && empty( $data['email'] ) ) {
			$data['campaign']['activity'] = $activity;
		}

		// Snapshot operational notices only where they are displayed, independently of report filters.
		if ( empty( $data['email'] ) && empty( $data['campaign']['id'] ) && ! $activity ) {
			$data['welcome'] = ! in_array( true, array_column( $data['config']['connections'], 'isConnected' ), true ) && self::is_starter_site();

			$attention = Automation_Attention::get();
			if ( is_wp_error( $attention ) ) {
				$data['automation_attention_error'] = $attention->get_error_message();
			} else {
				$data['automation_attention'] = $attention;
			}
		}

		// The report components fetch their data on mount if the user dismisses the welcome screen.
		if ( empty( $data['welcome'] ) ) {
			Preload::load( $data );
		}

		// Localize the script.
		wp_add_inline_script(
			'noptin-dashboard',
			'window.noptinDashboard = ' . wp_json_encode( $data ) . ';',
			'before'
		);

		wp_set_script_translations( 'noptin-dashboard', 'newsletter-optin-box', noptin()->plugin_path . 'languages' );

		// Load the css.
		wp_enqueue_style(
			'noptin-dashboard',
			plugin_dir_url( __FILE__ ) . 'assets/css/style-dashboard.css',
			array( 'wp-components' ),
			$config['version']
		);
	}

	/**
	 * Check site-wide progress independently of the selected reporting period.
	 *
	 * @return bool
	 */
	public static function is_starter_site() {
		global $wpdb;

		// Stop at two rows, including inactive subscribers. Never send their addresses to the browser.
		$emails = $wpdb->get_col( "SELECT email FROM {$wpdb->prefix}noptin_subscribers LIMIT 2" );
		if ( $wpdb->last_error || count( $emails ) > 1 || ( $emails && 0 !== strcasecmp( $emails[0], get_option( 'admin_email' ) ) ) ) {
			return false;
		}

		$posts = $wpdb->get_results(
			"SELECT ID, post_type FROM {$wpdb->posts}
			WHERE post_type IN ('noptin-campaign', 'noptin-form')
			AND post_status NOT IN ('trash', 'auto-draft') LIMIT 2"
		);
		if ( $wpdb->last_error || count( $posts ) > 1 ) {
			return false;
		}
		if ( $posts && 'noptin-form' !== $posts[0]->post_type ) {
			return false;
		}

		// A saved workflow is progress even if it never sends an email.
		$rules = noptin_get_automation_rules( array( 'per_page' => 1 ) );
		if ( is_wp_error( $rules ) || ! empty( $rules ) ) {
			return false;
		}
		if ( ! $posts ) {
			return true;
		}

		// Older installs have no sample marker. Normalize both forms to account for fields added during setup.
		$form   = ( new \Hizzle\Noptin\Forms\Form( $posts[0]->ID ) )->get_all_data();
		$sample = \Hizzle\Noptin\Forms\Main::get_default_form()->get_all_data();
		unset( $form['id'], $sample['id'] );
		return $form === $sample;
	}

	/**
	 * Read history without requiring the recipient to be a subscriber.
	 *
	 * @param string $email Exact email address to inspect.
	 * @return array Recipient dashboard data.
	 */
	public static function get_email_overview( $email ) {
		if ( ! is_string( $email ) || ! is_email( $email ) ) {
			return array();
		}

		$data       = array(
			'address'  => $email,
			'limit'    => \Hizzle\Noptin\Subscribers\Activity_Timeline::LIMIT,
			'back_url' => admin_url( 'admin.php?page=noptin' ),
		);

		$referrer = wp_get_referer();
		// Only return to this site's dashboard script, preserving its existing filters.
		if ( $referrer && strtok( $referrer, '?' ) === admin_url( 'admin.php' ) ) {
			parse_str( wp_parse_url( $referrer, PHP_URL_QUERY ) ?: '', $query );
			if ( 'noptin' === ( $query['page'] ?? null ) ) {
				$data['back_url'] = $referrer;
			}
		}
		$subscriber = noptin_get_subscriber( $email );

		$data['avatar_url'] = $subscriber->exists() ? $subscriber->get_avatar_url() : get_avatar_url( $email, array( 'size' => 64 ) );
		if ( $subscriber->exists() ) {
			$data['subscription'] = array(
				'status' => $subscriber->get_status(),
				'name'   => $subscriber->get_name(),
			);
			if ( current_user_can( get_noptin_collection_capability( 'subscribers' ) ) ) {
				$data['subscription']['url'] = $subscriber->get_edit_url();
			}
			$joined               = $subscriber->get_date_created();
			if ( $joined instanceof \DateTimeInterface ) {
				$data['subscription']['joined'] = wp_date( get_option( 'date_format' ), $joined->getTimestamp() );
			}
		}
		$timeline = \Hizzle\Noptin\Subscribers\Activity_Timeline::get( $email );
		if ( is_wp_error( $timeline ) ) {
			$data['timeline_error'] = $timeline->get_error_message();
		} else {
			$data['timeline'] = $timeline;
		}

		return $data;
	}
}
