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
			$data['welcome'] = self::is_starter_site();

			if ( $data['welcome'] ) {
				$data['recent_work'] = self::get_recent_work();
			}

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
	 * Keep the next scheduled send and recent work visible even when one state has many campaigns.
	 * Only expose editable, top-level emails, never recipients, message bodies or child sends.
	 *
	 * @return array
	 */
	public static function get_welcome_campaigns() {
		$items  = array();
		$groups = array(
			'draft'  => array( 'draft', array( 'newsletter', 'automation' ) ),
			'future' => array( 'future', array( 'newsletter', 'automation' ) ),
			'active' => array( 'publish', array( 'automation' ) ),
			'review' => array( 'publish', array( 'newsletter' ) ),
		);
		foreach ( $groups as $state => list( $status, $types ) ) {
			$posts = get_posts(
				array(
					'post_type'              => 'noptin-campaign',
					'post_parent'            => 0,
					'post_status'            => $status,
					'posts_per_page'         => 2,
					'orderby'                => 'future' === $status ? 'date' : 'modified',
					'order'                  => 'future' === $status ? 'ASC' : 'DESC',
					'update_post_term_cache' => false,
					'meta_query'             => array(
						array(
							'key'     => 'campaign_type',
							'value'   => $types,
							'compare' => 'IN',
						),
					),
				)
			);

			foreach ( $posts as $post ) {
				// Loading an Email by ID can publish overdue campaigns or migrate legacy content.
				// This preview must never start delivery or modify records on a dashboard visit.
				$slug = get_post_meta( $post->ID, 'campaign_type', true );
				$type = \Hizzle\Noptin\Emails\Main::get_email_type( $slug );
				if ( ! $type || ! current_user_can( 'edit_post', $post->ID ) || ! current_user_can_manage_noptin_campaign_type( $slug ) ) {
					continue;
				}
				$name   = $post->post_title;
				$detail = '';
				if ( '' === $name ) {
					$data = get_post_meta( $post->ID, 'campaign_data', true );
					$name = $data['subject'] ?? '';
				}
				if ( 'future' === $status ) {
					$date   = get_post_datetime( $post, 'date', 'gmt' );
					$detail = $date ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T', $date->getTimestamp() ) : '';
				} elseif ( 'active' === $state ) {
					$trigger = get_post_meta( $post->ID, 'automation_type', true );
					$detail  = $type->get_sub_type( $trigger )['label'] ?? '';
				}

				$items[] = array(
					'id'       => $post->ID,
					'modified' => (int) get_post_timestamp( $post, 'modified' ),
					'state'    => $state,
					'name'     => is_string( $name ) ? $name : '',
					'detail'   => $detail,
					'edit_url' => add_query_arg( 'noptin_campaign', $post->ID, $type->get_add_url() ),
				);
			}
		}
		return $items;
	}

	/**
	 * Return editable work in modification order. Connected services come from the live catalog.
	 *
	 * @return array
	 */
	public static function get_recent_work() {
		$items  = self::get_welcome_campaigns();
		$forms  = get_posts(
			array(
				'post_type'              => 'noptin-form',
				'post_status'            => 'publish',
				'orderby'                => 'modified',
				'posts_per_page'         => 3, // Allow for the installation sample.
				'update_post_term_cache' => false,
			)
		);
		$sample = \Hizzle\Noptin\Forms\Main::get_default_form()->get_all_data();
		unset( $sample['id'] );
		$count = 0;
		foreach ( $forms as $post ) {
			$url = get_edit_post_link( $post->ID, 'raw' );
			if ( ! $url ) {
				continue;
			}
			// Older installs have no sample marker. Keep customized copies discoverable.
			$form = ( new \Hizzle\Noptin\Forms\Form( $post->ID ) )->get_all_data();
			unset( $form['id'] );
			if ( $form === $sample ) {
				continue;
			}
			$items[] = array(
				'id'       => $post->ID,
				'state'    => 'form',
				'name'     => $post->post_title,
				'edit_url' => $url,
				'modified' => (int) get_post_timestamp( $post, 'modified' ),
			);
			if ( ++$count >= 2 ) {
				break;
			}
		}

		if ( current_user_can( get_noptin_collection_capability( 'automation_rules' ) ) ) {
			// Email-backed rules already appear as automated campaigns. Child steps have no editor of their own.
			$rules = noptin_get_automation_rules(
				array(
					'parent_id'     => 0,
					'action_id_not' => 'email',
					'status'        => true,
					'orderby'       => 'updated_at',
					'order'         => 'DESC',
					'per_page'      => 2,
				)
			);
			if ( ! is_wp_error( $rules ) ) {
				foreach ( $rules as $rule ) {
					$date    = $rule->get_updated_at() ?: $rule->get_created_at();
					$items[] = array(
						'id'       => $rule->get_id(),
						'state'    => 'workflow',
						'name'     => $rule->get_formatted_workflow_name(),
						'edit_url' => $rule->get_edit_url(),
						'modified' => $date ? $date->getTimestamp() : 0,
					);
				}
			}
		}

		return wp_list_sort( $items, 'modified', 'DESC' );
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

		// Counters survive log retention. Logs also cover campaigns whose post was deleted.
		$sent = $wpdb->get_var(
			"SELECT 1 FROM {$wpdb->postmeta} m
			INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE m.meta_key = '_noptin_sends' AND m.meta_value > 0 AND p.post_type = 'noptin-campaign' LIMIT 1"
		);
		if ( $wpdb->last_error || $sent ) {
			return false;
		}

		$sent = $wpdb->get_var(
			"SELECT 1 FROM {$wpdb->prefix}noptin_email_logs
			WHERE campaign_id > 0 AND activity = 'send' AND activity_info = '1' LIMIT 1"
		);
		if ( $wpdb->last_error || $sent ) {
			return false;
		}

		return true;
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
