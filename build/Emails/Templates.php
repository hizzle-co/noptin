<?php

/**
 * Main templates class.
 *
 * @since   3.0.0
 * @package Noptin
 */

namespace Hizzle\Noptin\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Main templates class.
 */
class Templates {

	/**
	 * Inits the main templates class.
	 *
	 */
	public static function init() {
		add_action( 'noptin_refresh_email_templates', array( __CLASS__, 'refresh_templates' ) );
		add_filter( 'noptin_email_settings_misc', array( __CLASS__, 'add_templates' ), 10, 2 );
		add_filter( 'noptin_get_default_email_props', array( __CLASS__, 'add_template' ), 100, 2 );
	}

	/**
	 * Refreshes all known email templates.
	 *
	 */
	public static function refresh_templates() {

		// Fetch the templates.
		$result = \Noptin_COM::process_api_response( wp_remote_get( 'https://noptin.com/email-templates/list.json' ) );
		if ( is_array( $result ) ) {
			$result = json_decode( wp_json_encode( $result ), true );
			update_option( 'noptin_email_templates', $result, false );
		}
	}

	/**
	 * Retrieves local templates.
	 *
	 * @return \Hizzle\Noptin\Emails\Email[]
	 */
	public static function get_local_templates() {
		return array_map(
			'noptin_get_email_campaign_object',
			get_posts(
				array(
					'numberposts'            => -1,
					'post_type'              => 'noptin-campaign',
					'orderby'                => 'menu_order',
					'order'                  => 'ASC',
					'suppress_filters'       => true, // DO NOT allow WPML to modify the query
					'cache_results'          => true,
					'update_post_term_cache' => false,
					'post_status'            => array( 'publish' ),
					'meta_query'             => array(
						array(
							'key'   => 'campaign_type',
							'value' => 'email_template',
						),
					),
				)
			)
		);
	}

	/**
	 * Resolve the preview color from Brand Info, then the site's own palette.
	 *
	 * @return string Empty when the preview should use the default email color.
	 */
	private static function preview_color() {
		$color = get_noptin_option( 'brand_color' );
		if ( is_string( $color ) && sanitize_hex_color( trim( $color ) ) ) {
			return trim( $color );
		}

		// WordPress has no single brand color. Avoid picking an arbitrary core swatch.
		$palettes = wp_get_global_settings( array( 'color', 'palette' ) );
		foreach ( array( 'custom', 'theme' ) as $origin ) {
			$colors = wp_list_pluck( $palettes[ $origin ] ?? array(), 'color', 'slug' );
			foreach ( array( 'brand', 'primary', 'accent', 'accent-1' ) as $slug ) {
				if ( isset( $colors[ $slug ] ) && is_string( $colors[ $slug ] ) && sanitize_hex_color( $colors[ $slug ] ) ) {
					return $colors[ $slug ];
				}
			}
		}

		return '';
	}

	/**
	 * Preview the configured footer without creating a subscriber or live unsubscribe link.
	 *
	 * @param string $company Company or site name.
	 * @return string
	 */
	private static function preview_footer( $company ) {
		$footer = get_noptin_footer_text();
		if ( ! is_string( $footer ) || '' === trim( $footer ) ) {
			$footer = get_default_noptin_footer_text();
		}

		// Keep visible text and line breaks. Render it as plain text in the admin preview.
		$footer = preg_replace( '#<br\s*/?>|</p>#i', "\n", $footer );
		$footer = add_noptin_merge_tags(
			wp_strip_all_tags( $footer ),
			array(
				'blog_name'        => get_bloginfo( 'name' ) ?: $company,
				'blog_description' => get_bloginfo( 'description' ),
				'noptin_company'   => $company,
				'home_url'         => home_url(),
				'year'             => wp_date( 'Y' ),
				'noptin'           => 'Noptin',
				'unsubscribe_url'  => __( 'Unsubscribe', 'newsletter-optin-box' ),
			)
		);

		return html_entity_decode( trim( $footer ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Resolve each Brand Info field independently, keeping a backup for failed logo requests.
	 *
	 * @return array
	 */
	private static function preview_branding() {
		$domain  = wp_parse_url( home_url(), PHP_URL_HOST );
		$company = get_noptin_option( 'company', '' );
		$name    = is_string( $company ) ? trim( $company ) : '';
		if ( '' === $name ) {
			$name = trim( get_bloginfo( 'name' ) );
		}

		$logo    = get_noptin_option( 'logo_url', '' );
		$logo_id = get_theme_mod( 'custom_logo' );
		$logos   = array(
			is_string( $logo ) ? esc_url_raw( trim( $logo ), array( 'https', 'http' ) ) : '',
			$logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : false,
		);

		$name = '' === $name ? $domain : $name;

		return array(
			'name'   => html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'logos'  => array_values( array_unique( array_filter( $logos ) ) ),
			'icons'  => array_values( array_filter( array( get_site_icon_url( 96 ), noptin()->plugin_url . 'includes/assets/images/logo.png' ) ) ),
			'color'  => self::preview_color(),
			'footer' => self::preview_footer( $name ),
		);
	}

	/**
	 * Add templates.
	 *
	 * @param array $settings The settings.
	 * @param string $script The script.
	 * @return array
	 */
	public static function add_templates( $settings, $script ) {
		if ( 'view-campaigns' !== $script && 'email-editor' !== $script ) {
			return $settings;
		}

		// The campaign list can switch to Templates without a page load, even with AI or cloud templates disabled.
		if ( 'view-campaigns' === $script ) {
			$settings['template_branding'] = self::preview_branding();
		}

		$template_options = get_noptin_option( 'templates' );
		$hide_cloud       = is_array( $template_options ) && ! empty( $template_options['hide_cloud'] );
		$hide_custom      = is_array( $template_options ) && ! empty( $template_options['hide_custom'] );

		$local_templates = array();
		if ( ! $hide_custom && apply_filters( 'noptin_show_local_templates', true ) ) {
			foreach ( self::get_local_templates() as $template ) {
				$local_templates[] = array(
					'id'   => $template->id,
					'slug' => $template->name,
					'name' => empty( $template->name ) ? $template->subject : $template->name,
				);
			}
		}

		if ( ! empty( $local_templates ) ) {
			$settings['local_templates'] = $local_templates;
		}

		if ( $hide_cloud ) {
			return $settings;
		}

		$templates = get_option( 'noptin_email_templates', array() );

		if ( ! is_array( $templates ) || empty( $templates ) ) {
			$templates = wp_json_file_decode( plugin_dir_path( __FILE__ ) . 'templates.json', array( 'associative' => true ) );
		}

		if ( ! is_array( $templates ) || empty( $templates ) ) {
			return $settings;
		}

		$settings['templates'] = $templates;

		return $settings;
	}

	/**
	 * Add template.
	 *
	 * @param array $props The props.
	 * @return array
	 */
	public static function add_template( $props, $edited_campaign ) {
		$template = $edited_campaign->get( 'noptin_source_template' );

		if ( empty( $template ) || 'blank' === $template ) {
			return $props;
		}

		// Check if the template exists locally.
		if ( false !== strpos( $template, 'noptin_campaign_' ) ) {
			$email = noptin_get_email_campaign_object( str_replace( 'noptin_campaign_', '', $template ) );

			if ( empty( $email->id ) ) {
				wp_die( 'Could not load template.' );
			}

			$template = array(
				'content' => $email->content,
				'options' => array_filter(
					array(
						'color'             => $email->get( 'color' ),
						'button_background' => $email->get( 'button_background' ),
						'button_color'      => $email->get( 'button_color' ),
						'background_color'  => $email->get( 'background_color' ),
						'custom_css'        => $email->get( 'custom_css' ),
						'font_family'       => $email->get( 'font_family' ),
						'font_size'         => $email->get( 'font_size' ),
						'font_style'        => $email->get( 'font_style' ),
						'font_weight'       => $email->get( 'font_weight' ),
						'line_height'       => $email->get( 'line_height' ),
						'link_color'        => $email->get( 'link_color' ),
						'block_css'         => $email->get( 'block_css' ),
						'background_image'  => $email->get( 'background_image' ),
						'attachments'       => $email->get( 'attachments' ),
						'email_type'        => $email->get_email_type(),
						'template'          => $email->get_template(),
					)
				),
			);

			if ( 'visual' !== $email->get_email_type() ) {
				$template[ 'content_' . $email->get_email_type() ] = $email->get_content( $email->get_email_type() );
			}
		} else {
			$template = \Noptin_COM::process_api_response( wp_remote_get( "https://noptin.com/email-templates/{$template}.json" ) );

			if ( is_wp_error( $template ) ) {
				wp_die( 'Could not fetch template code:- ' . esc_html( $template->get_error_message() ) );
			}

			$template = json_decode( wp_json_encode( $template ), true );
		}

		$content = Template_Placeholders::apply( $template['content'], $edited_campaign );
		if ( is_wp_error( $content ) ) {
			wp_die( esc_html( $content->get_error_message() ), '', array( 'back_link' => true ) );
		}

		// Reusable templates keep the footer token until imported into a campaign.
		$props['content_visual'] = 'email_template' === $edited_campaign->type ? $content : noptin_resolve_email_footer( $content );

		return array_merge(
			$props,
			$template['options']
		);
	}
}
