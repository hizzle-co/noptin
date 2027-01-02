<?php

/**
 * Core functions
 *
 * Contains core functions.
 *
 * @since             1.0.4
 * @package           Noptin
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Returns a reference to the main Noptin instance.
 *
 * @since 1.0.4
 * @return  Noptin An object containing a reference to Noptin.
 */
function noptin() {
	return Noptin::instance();
}

/**
 * Retrieves all noptin options
 *
 * @return  array   options
 * @access  public
 * @since   1.0.6
 */
function get_noptin_options() {
	$options = get_option( 'noptin_options', array() );

	if ( is_object( $options ) ) {
		$options = (array) $options;
	}

	if ( ! is_array( $options ) || empty( $options ) ) {
		// Options are also read during plugins_loaded, before translations can safely load.
		$options = array(
			'success_message' => did_action( 'init' )
				? __( 'Thanks for subscribing to our newsletter', 'newsletter-optin-box' )
				: 'Thanks for subscribing to our newsletter',
		);
	}

	return $options;
}

/**
 * Retrieves an option from the db
 *
 * @return  mixed|null   option or null
 * @param   string $key The option key.
 * @param   mixed  $default_value The default value for the option.
 * @param   bool   $default_if_empty Whether to return the default for an empty string.
 * @access  public
 * @since   1.0.5
 */
function get_noptin_option( $key, $default_value = null, $default_if_empty = false ) {

	$options = get_noptin_options();
	$value   = $default_value;
	if ( isset( $options[ $key ] ) ) {
		$value = $options[ $key ];
	}

	if ( $default_if_empty && is_string( $value ) && '' === trim( $value ) ) {
		$value = $default_value;
	}

	$value = map_deep( $value, 'noptin_sanitize_booleans' );
	$value = apply_filters( "get_noptin_option_$key", $value );
	return apply_filters( 'get_noptin_option', $value, $key );
}

/**
 * Updates noptin options
 *
 * @return  void
 * @param   array $options The updated Noptin options.
 * @access  public
 * @since   1.0.5
 */
function update_noptin_options( $options ) {
	update_option( 'noptin_options', $options );
}

/**
 * Updates a single option
 *
 * @return  void
 * @param   string $key The key to update.
 * @param   mixed  $value The new value.
 * @access  public
 * @since   1.0.5
 */
function update_noptin_option( $key, $value ) {

	$options         = get_noptin_options();
	$options[ $key ] = $value;
	update_noptin_options( $options );
}

/**
 * Returns the noptin action url
 *
 * @return  string
 * @global WP_Rewrite $wp_rewrite WordPress rewrite component.
 * @param   string $action The action to execute.
 * @param   string $value  Optional. The value to pass to the action handler.
 * @param   bool   $use_empty_template  Optional. Whether or not to use an empty template.
 * @access  public
 * @since   1.0.6
 */
function get_noptin_action_url( $action, $value = false, $use_empty_template = false ) {
	$data = empty( $value ) ? array() : json_decode( noptin_decrypt( $value ), true );
	if ( is_array( $data ) ) {
		$data['noptin_ns'] = $action;
		unset( $data['nte'] );
		if ( $use_empty_template ) {
			$data['nte'] = 1;
		}

		try {
			$value  = noptin_encrypt_action_data( $data );
			$action = false;
		} catch ( Exception $error ) {
			// Rebuild a legacy payload even if the supplied value was already action-bound.
			unset( $data['noptin_ns'], $data['nte'] );
			$value = empty( $value ) ? false : noptin_encrypt( wp_json_encode( $data ) );
		}
	}

	$home_url = apply_filters( 'noptin_action_url_home_url', get_home_url() );

	// If home url does not have query vars, add a trailing slash.
	if ( false === strpos( $home_url, '?' ) ) {
		$home_url = trailingslashit( $home_url );
	}

	return add_query_arg(
		array(
			'noptin_ns' => false === $action ? false : rawurlencode( $action ),
			'nv'        => empty( $value ) ? false : rawurlencode( $value ),
			'nte'       => false === $action ? false : $use_empty_template,
		),
		$home_url
	);
}

/**
 * Check whether a URL is this site's unpersonalized built-in preferences page.
 *
 * @param mixed $url Saved preferences URL.
 * @return bool Whether the URL can be replaced with a fresh recipient action URL.
 */
function noptin_is_default_manage_preferences_url( $url ) {
	if ( ! is_string( $url ) || '' === $url ) {
		return false;
	}

	// Extract query parameters.
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

	// Decode encrypted action data, if present.
	$data = null;

	if ( isset( $query['nv'] ) && is_string( $query['nv'] ) ) {
		$data = json_decode( noptin_decrypt( $query['nv'] ), true );
	}

	// Check for a plain or encrypted manage preferences action.
	$is_plain_action = 'manage_preferences' === ( $query['noptin_ns'] ?? '' )
		&& empty( $query['nv'] );

	$is_encrypted_action = array(
		'noptin_ns' => 'manage_preferences',
	) === $data;

	if ( ! $is_plain_action && ! $is_encrypted_action ) {
		return false;
	}

	// Remove action-specific query parameters.
	$action_args = array( 'noptin_ns', 'nv', 'nte', 'noptin_key' );

	$saved_base = (array) wp_parse_url(
		remove_query_arg( $action_args, $url )
	);

	$default_base = (array) wp_parse_url(
		remove_query_arg( $action_args, get_noptin_action_url( 'manage_preferences' ) )
	);

	// Normalize missing root paths.
	$saved_base['path']   = $saved_base['path'] ?? '/';
	$default_base['path'] = $default_base['path'] ?? '/';

	return $saved_base === $default_base;
}

/**
 * Checks if this is a noptin actions page
 *
 * @return  bool
 * @since   1.2.0
 */
function is_noptin_actions_page() {
	$matched_var = get_query_var( 'noptin_newsletter' );
	return ! empty( $_GET['noptin_ns'] ) || ! empty( $matched_var ) || ( isset( $_GET['nv'] ) && is_string( $_GET['nv'] ) && 0 === strpos( $_GET['nv'], 'v1:' ) );
}

/**
 * Identify legacy and action-bound links before applying email tracking or UTM parameters.
 *
 * @param string $url URL to inspect.
 * @return bool
 */
function noptin_is_action_url( $url ) {
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
	return ! empty( $query['noptin_ns'] ) || ( isset( $query['nv'] ) && is_string( $query['nv'] ) && 0 === strpos( $query['nv'], 'v1:' ) );
}

/**
 * Returns post types.
 *
 * @since 1.0.4
 */
function noptin_get_post_types() {
	$return     = array();
	$args       = array(
		'public'  => true,
		'show_ui' => true,
	);
	$post_types = get_post_types( $args, 'objects' );

	foreach ( $post_types as $obj ) {
		$return[ $obj->name ] = $obj->label;
	}
	unset( $return['attachment'] );

	return $return;
}

/**
 * Checks whether subscription forms should be displayed.
 *
 * @since 1.0.7
 * @return bool
 */
function noptin_should_show_optins() {

	$show                 = true;
	$hide_if_subscribed   = get_noptin_option( 'hide_from_subscribers', false );
	$always_show_to_admin = get_noptin_option( 'always_show_to_admin', true );

	if ( $hide_if_subscribed && current_user_can( get_noptin_capability() ) && $always_show_to_admin ) {
		$hide_if_subscribed = false;
	}

	if ( ! empty( $_COOKIE['noptin_hide'] ) || ( $hide_if_subscribed && noptin_is_subscriber() ) ) {
		$show = false;
	}

	if ( noptin_is_preview() ) {
		$show = true;
	}

	return apply_filters( 'noptin_should_show_optins', $show );
}

/**
 * This will replace the first half of a string with "*" characters.
 *
 * @param string $string The string to obfuscate.
 * @since 1.1.0
 * @return string
 */
function noptin_obfuscate_string( $string ) {
	$length            = strlen( $string );
	$obfuscated_length = ceil( $length / 2 );
	$string            = str_repeat( '*', $obfuscated_length ) . substr( $string, $obfuscated_length );
	return $string;
}

/**
 * Callback to obfuscate an email address.
 *
 * @param string $m The mail to obfuscate.
 * @internal
 * @ignore
 */
function _noptin_obfuscate_email_addresses_callback( $m ) {
	$one   = $m[1] . str_repeat( '*', strlen( $m[2] ) );
	$two   = $m[3] . str_repeat( '*', strlen( $m[4] ) );
	$three = $m[5];
	return sprintf( '%s@%s.%s', $one, $two, $three );
}

/**
 * Obfuscates email addresses in a string.
 *
 * @param string $string possibly containing email address.
 * @since 1.1.0
 * @return string
 */
function noptin_obfuscate_email_addresses( $string ) {
	return preg_replace_callback( '/([\w\.]{1,4})([\w\.]*)\@(\w{1,2})(\w*)\.(\w+)/', '_noptin_obfuscate_email_addresses_callback', $string );
}

/**
 * Returns a link to add a new newsletter campaign.
 *
 * @since 1.2.0
 * @return string
 */
function get_noptin_new_newsletter_campaign_url() {

	$param = array(
		'page'              => 'noptin-email-campaigns',
		'noptin_email_type' => 'newsletter',
	);
	return add_query_arg( $param, admin_url( '/admin.php' ) );
}

/**
 * Returns a path to the includes dir.
 *
 * @param string $append The path to append to the include dir path.
 * @return string
 * @since 1.2.0
 */
function get_noptin_include_dir( $append = '' ) {
	return get_noptin_plugin_path( "includes/$append" );
}

/**
 * Returns a path to the noptin dir.
 *
 * @since 1.2.3
 * @param string $append The path to append to the include dir path.
 * @return string
 */
function get_noptin_plugin_path( $append = '' ) {
	return plugin_dir_path( Noptin::$file ) . $append;
}

/**
 * Includes a file.
 *
 * @param string $file The file path.
 * @param array  $args Defaults to an empty array.
 * @since 1.2.0
 */
function noptin_ob_get_clean( $file, $args = array() ) {

	// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
	extract( $args, EXTR_SKIP );
	ob_start();
	include $file;
	return ob_get_clean();
}

/**
 * Returns the appropriate capability to check against
 *
 * @since 1.2.2
 * @return string capability to check against
 * @param string $capalibilty Optional. The alternative capability to check against.
 */
function get_noptin_capability( $capalibilty = 'manage_noptin' ) {

	if ( current_user_can( 'manage_options' ) ) {
		return 'manage_options';
	}

	// Are we allowing editors to manage noptin?
	if ( get_noptin_option( 'allow_editors', false ) && current_user_can( 'edit_others_posts' ) ) {
		return 'edit_others_posts';
	}

	return $capalibilty;
}

/**
 * Checks if current user can manage noptin.
 */
function current_user_can_manage_noptin() {
	return current_user_can( get_noptin_capability() );
}

/**
 * Returns the capability used to manage a CRUD collection.
 *
 * @param string $collection_name Collection name.
 * @return string
 */
function get_noptin_collection_capability( $collection_name ) {
	return 'manage_noptin_' . str_replace( '-', '_', sanitize_key( $collection_name ) );
}

/**
 * Formats a query instant with exact seconds and the site's historical offset.
 *
 * Construct in UTC before converting to avoid repeated-hour setTimestamp bugs
 * in older PHP versions. Machine dates must bypass localized display filters.
 *
 * @param int $timestamp Unix timestamp.
 * @return string ISO 8601 date in the site timezone.
 */
function noptin_get_query_date( $timestamp ) {
	return ( new \DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( wp_timezone() )->format( DATE_ATOM );
}

/**
 * Returns a capability that lets the current user open the Noptin menu.
 *
 * @return string
 */
function get_noptin_menu_capability() {
	if ( function_exists( 'noptin' ) && isset( noptin()->db()->store ) ) {
		foreach ( noptin()->db()->store->get_collections() as $collection ) {
			$capability = get_noptin_collection_capability( $collection->get_name() );
			if ( current_user_can( $capability ) ) {
				return $capability;
			}
		}
	}

	// Forms are a post type rather than a datastore collection, so check their access separately.
	if ( current_user_can( 'manage_noptin_forms' ) ) {
		return 'manage_noptin_forms';
	}

	$capability = false;
	if ( function_exists( 'get_noptin_accessible_campaign_type_capability' ) ) {
		$capability = get_noptin_accessible_campaign_type_capability();
	}

	return $capability ? $capability : get_noptin_capability();
}

/**
 * Gets and includes template files.
 *
 * @since 1.2.2
 * @param mixed  $template_name The file name of the template to load.
 * @param array  $args (default: array()).
 * @param string $template_path (default: 'noptin').
 * @param string $default_path (default: 'templates').
 */
function get_noptin_template( $template_name, $args = array(), $template_path = 'noptin', $default_path = '' ) {

	$the_template_path = locate_noptin_template( $template_name, $template_path, $default_path );

	if ( ! empty( $the_template_path ) ) {
		if ( $args && is_array( $args ) ) {
			// Merge-tag attributes can contain subscriber data; never overwrite the resolved path.
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Existing template variable API.
			extract( $args, EXTR_SKIP );
		}

		include $the_template_path;
	}
}

/**
 * Locates a template and returns the path for inclusion.
 *
 * This is the load order:
 *
 *      yourtheme       /   $template_path  /   $template_name
 *      yourtheme       /   noptin-$template_name
 *      $default_path   /   $template_name
 *
 * @since 1.2.2
 * @param string      $template_name The template's file name.
 * @param string      $template_path (default: 'noptin').
 * @param string|bool $default_path (default: 'templates') False to not load a default.
 * @return string
 */
function locate_noptin_template( $template_name, $template_path = 'noptin', $default_path = '' ) {

	// Look within passed path within the theme - this is priority.
	$template = locate_template(
		array(
			trailingslashit( $template_path ) . $template_name,
			"noptin-$template_name",
		)
	);

	// Get default template.
	if ( ! $template && false !== $default_path ) {
		if ( empty( $default_path ) ) {
			$default_path = get_noptin_plugin_path( 'templates' );
		}

		if ( file_exists( trailingslashit( $default_path ) . $template_name ) ) {
			$template = trailingslashit( $default_path ) . $template_name;
		}
	}

	// Return what we found.
	return apply_filters( 'locate_noptin_template', $template, $template_name, $template_path, $default_path );
}

/**
 * Get current user IP Address.
 *
 * @since 1.2.3
 * @return string
 */
function noptin_get_user_ip() {

	if ( isset( $_SERVER['HTTP_X_REAL_IP'] ) ) {
		return sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) );
	}

	if ( isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
		// Proxy servers can send through this header like this: X-Forwarded-For: client1, proxy1, proxy2
		// Make sure we always only send through the first IP in the list which should always be the client IP.
		return (string) rest_is_ip_address( trim( current( preg_split( '/,/', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) ) ) );
	}

	if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
		return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
	}

	return '';
}

/**
 * GeoLocates an ip address.
 *
 * @since 1.2.3
 * @param string $ip_address Optional. The ip address to located. Default's to the current user's IP Address.
 * @return bool|array
 * @deprecated
 */
function noptin_locate_ip_address( $ip_address = '' ) {

	// Prepare ip address.
	if ( empty( $ip_address ) ) {
		$ip_address = noptin_get_user_ip();
	}

	// Ensure that it is valid.
	if ( empty( $ip_address ) || ! rest_is_ip_address( $ip_address ) ) {
		return false;
	}

	// Try fetching from the cache.
	$transient_name = md5( "noptin_geolocation_cache_$ip_address" );

	if ( get_transient( $transient_name ) ) {
		return get_transient( $transient_name );
	}

	// Retrieve API key.
	$api_key = get_noptin_option( 'ipgeolocation_io_api_key' );

	if ( empty( $api_key ) ) {
		return noptin_locate_ip_address_alt( $ip_address );
	}

	// Geolocate the ip.
	$url      = add_query_arg(
		array(
			'apiKey' => $api_key,
			'ip'     => $ip_address,
			'fields' => 'city,continent_name,country_name,state_prov,zipcode,country_flag,currency,time_zone,latitude,longitude,calling_code',
		),
		'https://api.ipgeolocation.io/ipgeo'
	);
	$response = wp_remote_get( $url );

	if ( is_wp_error( $response ) ) {
		return false;
	}

	$geo = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( empty( $geo ) ) {
		log_noptin_message( __( 'Error fetching GeoLocation information.', 'newsletter-optin-box' ) );
		return false;
	}

	if ( ! empty( $geo['time_zone'] ) ) {
		$geo['time zone'] = $geo['time_zone']['name'] . ' GMT ' . $geo['time_zone']['offset'];
	}

	if ( ! empty( $geo['currency'] ) ) {
		$geo['currency'] = $geo['currency']['name'];
	}

	if ( ! empty( $geo['continent_name'] ) ) {
		$geo['continent'] = $geo['continent_name'];
		unset( $geo['continent_name'] );
	}

	if ( ! empty( $geo['country_name'] ) ) {
		$geo['country']         = $geo['country_name'];
		unset( $geo['country_name'] );
	}

	if ( ! empty( $geo['state_prov'] ) ) {
		$geo['state']           = $geo['state_prov'];
		unset( $geo['state_prov'] );
	}

	$fields = noptin_clean( $geo );
	set_transient( $transient_name, $fields, HOUR_IN_SECONDS );
	return $fields;
}

/**
 * Alternate for geolocating an ip address.
 *
 * @since 1.3.1
 * @return bool|array
 */
function noptin_locate_ip_address_alt( $ip_address ) {

	// Ensure that we have an IP.
	if ( empty( $ip_address ) ) {
		return false;
	}

	// Maybe fetch from cache.
	$transient_name = md5( "noptin_geolocation_cache_$ip_address" );

	if ( get_transient( $transient_name ) ) {
		return get_transient( $transient_name );
	}

	// Retrieve API key.
	$geo = wp_remote_get( esc_url( "http://ip-api.com/json/$ip_address?fields=9978329" ) );

	if ( is_wp_error( $geo ) ) {
		return false;
	}

	// Prepare the data.
	$geo = json_decode( wp_remote_retrieve_body( $geo ) );
	if ( empty( $geo ) || 'success' !== $geo->status ) {
		log_noptin_message( __( 'Error fetching GeoLocation information.', 'newsletter-optin-box' ) );
		return false;
	}

	$location = array(
		'continent' => $geo->continent,
		'country'   => $geo->country,
		'state'     => $geo->regionName,
		'city'      => $geo->city,
		'latitude'  => $geo->lat,
		'longitude' => $geo->lon,
		'time zone' => $geo->timezone,
		'currency'  => $geo->currency,
	);

	$location = noptin_clean( $location );
	set_transient( $transient_name, $location, HOUR_IN_SECONDS );
	return $location;
}

/**
 * Returns GeoLocation fields.
 *
 * @since 2.0.0
 * @return array
 */
function noptin_geolocation_fields() {
	return array(
		'continent' => __( 'Continent', 'newsletter-optin-box' ),
		'country'   => __( 'Country', 'newsletter-optin-box' ),
		'state'     => __( 'State', 'newsletter-optin-box' ),
		'city'      => __( 'City', 'newsletter-optin-box' ),
		'latitude'  => __( 'Latitude', 'newsletter-optin-box' ),
		'longitude' => __( 'Longitude', 'newsletter-optin-box' ),
		'currency'  => __( 'Currency', 'newsletter-optin-box' ),
		'time zone' => __( 'Time Zone', 'newsletter-optin-box' ),
	);
}

/**
 * Converts a comma- or space-separated list of scalar values into an array.
 *
 * @since 1.2.3
 *
 * @param array|string $list List of values.
 * @param bool $strict Whether to only split on commas.
 * @return array Sanitized array of values.
 */
function noptin_parse_list( $list, $strict = false ) {

	if ( empty( $list ) ) {
		return array();
	}

	if ( wp_is_numeric_array( $list ) && is_scalar( $list[0] ) ) {
		$list = implode( ',', $list );
	}

	if ( ! is_array( $list ) ) {
		if ( $strict ) {
			$list = preg_split( '/,+/', $list, -1, PREG_SPLIT_NO_EMPTY );
		} else {
			$list = preg_split( '/[\s,]+/', $list, -1, PREG_SPLIT_NO_EMPTY );
		}
	}

	return map_deep( $list, 'trim' );
}

/**
 * Cleans up an array, comma- or space-separated list of integer values.
 *
 * @since 1.2.4
 *
 * @param array|string $list List of values.
 * @return array Sanitized array of values.
 */
function noptin_parse_int_list( $list, $cb = 'absint' ) {
	return array_map( $cb, noptin_parse_list( $list ) );
}

/**
 * Parses an array, comma- or space-separated list of post ids and urls.
 *
 * @since 1.2.4
 *
 * @param array|string $list List of values.
 * @return array Sanitized array of values.
 */
function noptin_parse_post_list( $list ) {

	// Convert to array.
	$list = noptin_parse_list( $list );

	// Treat numeric values as ids.
	$ids  = array_filter( $list, 'is_numeric' );

	// Assume the rest to be urls.
	$urls = array_diff( $list, $ids );

	// Return an array or ids and urls
	return array(
		'ids'  => array_map( 'absint', $ids ), // convert to integers.
		'urls' => array_map( 'noptin_clean_url', $urls ), // clean the urls.
	);
}

/**
 * Wrapper for is_singular() that takes post ids and urls as a parameter instead of post types.
 *
 * @since 1.2.4
 *
 * @param array|string $posts Array or comma/space-separrated List of post ids and urls to check against.
 * @return bool
 */
function noptin_is_singular( $posts = '' ) {

	// Looking for any single page.
	if ( empty( $posts ) ) {
		return is_singular();
	}

	// Parse the list into ids and urls.
	$posts = noptin_parse_post_list( $posts );

	// Check if the current post is in one of the post ids.
	$ids   = $posts['ids'];
	if ( ! empty( $ids ) && ( is_single( $ids ) || is_page( $ids ) || is_attachment( $ids ) ) ) {
		return true;
	}

	// Check if current url is in one of the urls.
	$current_url = noptin_clean_url();
	foreach ( $posts['urls'] as $url ) {
		// Wildcard match.
		if ( substr( $url, -1 ) === '*' && strpos( $current_url, rtrim( $url, '*' ) ) === 0 ) {
			return true;
		} elseif ( $url === $current_url ) {
			return true;
		}
	}

	// No match found.
	return false;
}

/**
 * Returns the hostname and path of a url.
 *
 * @since 1.2.4
 *
 * @param string $url The url to parse.
 * @return string
 */
function noptin_clean_url( $url = '' ) {

	// If no url is passed, use the current url.
	if ( empty( $url ) ) {
		$url = $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
	}

	// Remove query variables
	$clean_url = strtok( $url, '?' );

	// Remove the scheme and www parts.
	$clean_url = preg_replace( '#^(http(s)?://)?(www\.)?(.+\.)#i', '$4', $clean_url );

	// Take care of edge cases
	$clean_url = preg_replace( '#^http(s)?://#i', '', $clean_url );

	// remove forwad slash at the end of the url
	$clean_url = strtolower( untrailingslashit( $clean_url ) );

	return apply_filters( 'noptin_clean_url', $clean_url, $url );
}

/**
 * Cleans all non-iterable elements of an array or an object.
 *
 * @param string|array|object $var Data to sanitize.
 * @since 1.2.3
 * @return string|array
 */
function noptin_clean( $var ) {
	return map_deep( $var, 'sanitize_text_field' );
}

/**
 * Logs a message.
 *
 * @since 1.2.3
 * @param mixed  $message The message to log.
 * @param string $code   Optional. The error code.
 * @see get_logged_noptin_messages
 * @return bool.
 */
function log_noptin_message( $message, $code = 'error' ) {

	if ( is_wp_error( $message ) ) {
		$message = $message->get_error_message();
	}

	$message = noptin_clean( $message );

	// Next, retrieve the array of existing logged messages.
	$messages   = get_logged_noptin_messages();

	// Add our message.
	$messages[] = array(
		'level' => $code,
		'msg'   => $message,
		'time'  => current_time( 'mysql' ),
	);

	// Then save to the database.
	return update_option( 'noptin_logged_messages', $messages );
}

function noptin_has_alk() {
	return (bool) Noptin_COM::get_active_license_key();
}

/**
 * Logs a message.
 *
 * @since 1.2.3
 * @see log_noptin_message
 * @return array
 */
function get_logged_noptin_messages() {

	// Retrieve the logged messages.
	$messages = get_option( 'noptin_logged_messages', array() );

	// Ensure it is an array...
	if ( ! is_array( $messages ) ) {
		$messages = array();
	}

	// ... of no more than 20 elements.
	if ( 20 < count( $messages ) ) {
		$messages   = array_slice( $messages, -20 );
		update_option( 'noptin_logged_messages', $messages );
	}

	$prepared = array();

	foreach ( $messages as $message ) {
		if ( ! is_scalar( $message['msg'] ) ) {
			$message['msg'] = print_r( $message['msg'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		}
		$prepared[] = $message;
	}

	return $prepared;
}

/**
 * Sanitizes a slug
 *
 * @since 1.2.4
 * @param array|string $slug The slug to sanitize.
 * @return string|string[].
 */
function noptin_sanitize_title_slug( $slug = '' ) {
	$slug = str_ireplace( array( '_', '-' ), ' ', $slug );
	$slug = map_deep( $slug, 'ucwords' );
	return noptin_clean( $slug );
}

/**
 *  Returns a list of all form fields.
 *
 * @since 1.3.1
 * @return array An array of subscriber fields.
 * @deprecated
 */
function get_special_noptin_form_fields() {

	$fields = array();
	foreach ( get_noptin_custom_fields() as $custom_field ) {
		if ( empty( $custom_field['predefined'] ) ) {
			$fields[ $custom_field['merge_tag'] ] = $custom_field['label'];
		}
	}

	return $fields;
}

/**
 * Delete an action.
 *
 * You can pass extra arguments to the hooks, much like you can with `do_action()`.
 *
 * @since 3.0.0
 *
 * @param string $hook    (required). Name of the action hook. Default: none.
 * @param mixed  ...$arg Optional. Additional arguments to pass to callbacks when the hook triggers.
 * @return true|\WP_Error Result of removing the Noptin tasks.
 */
function delete_noptin_background_action( $hook, ...$args ) {

	// Delete in new task system.
	$deleted = \Hizzle\Noptin\Tasks\Main::delete_scheduled_task( $hook, $args, -1 );

	// Delete in wp-cron.
	wp_clear_scheduled_hook( $hook, $args );

	// Delete in action scheduler.
	if ( class_exists( 'ActionScheduler_DataController' ) && ActionScheduler_DataController::is_migration_complete() && function_exists( 'as_unschedule_action' ) ) {
		do {
			$unscheduled_action = as_unschedule_action( $hook, $args, 'noptin' );
		} while ( ! empty( $unscheduled_action ) );
	}

	return $deleted;
}

/**
 * Returns the next scheduled time for an action.
 */
function next_scheduled_noptin_background_action( $hook, ...$args ) {

	// Fetch from new task system.
	$task = \Hizzle\Noptin\Tasks\Main::get_next_scheduled_task( $hook, $args );

	if ( $task ) {
		return $task->get_date_scheduled() ? $task->get_date_scheduled()->getTimestamp() : time();
	}

	// Check in action scheduler.
	if ( class_exists( 'ActionScheduler_DataController' ) && ActionScheduler_DataController::is_migration_complete() && function_exists( 'as_next_scheduled_action' ) ) {
		$timestamp = as_next_scheduled_action( $hook, $args, 'noptin' );

		if ( is_numeric( $timestamp ) ) {
			return $timestamp;
		}
	}

	return wp_next_scheduled( $hook, $args );
}

/**
 * Creates a new background task.
 *
 * @param array $args Task arguments.
 *    - hook: Required. The hook to trigger, e.g, 'noptin_run_automation_rule'
 *    - status: The task status. Leave empty or set to 'pending' so that the task can run.
 *    - args: An array of arguments to pass when running the task.
 *    - subject: The task subject.
 *    - primary_id: The primary ID.
 *    - secondary_id: The secondary ID.
 *    - lookup_key: An optional lookup key.
 *    - date_scheduled: The date scheduled.
 */
function create_noptin_background_task( $args ) {
	return \Hizzle\Noptin\Tasks\Main::create( $args );
}

/**
 * Enqueue an action to run as soon as possible in the background.
 *
 * This is a wrapper for `do_action()`.
 *
 * You can pass extra arguments to the hooks, much like you can with `do_action()`.
 *
 * Example usage:
 *
 *     // The action callback function.
 *     function log_name( $name ) {
 *         // Log the name.
 *         log_noptin_message( $name, 'notice' );
 *     }
 *     add_action( 'log_name_in_the_background', 'log_name', 10, 1 );
 *
 *      // Ask Noptin to fire the hook in the background.
 *      do_noptin_background_action( 'log_name_in_the_background', 'Brian');
 *
 * @since 1.2.7
 *
 * @param string $tag    (required). Name of the action hook. Default: none.
 * @param mixed  ...$arg Optional. Additional arguments to pass to callbacks when the hook triggers.
 */
function do_noptin_background_action( $hook, ...$args ) {
	return create_noptin_background_task(
		array(
			'hook' => $hook,
			'args' => $args,
		)
	);
}

/**
 * Schedule an action to run once at some defined point in the future.
 *
 * This is similar to `do_noptin_background_action()` except that the
 * background task fires in the future instead of immeadiately.
 *
 * You can pass extra arguments to the hooks, much like you can with `do_action()`.
 *
 * Example usage:
 * ```php
 *     // The action callback function.
 *     function log_name( $name ) {
 *         // Log the name.
 *         log_noptin_message( $name, 'notice' );
 *     }
 *     add_action( 'log_name_after_a_day', 'log_name', 10, 1 );
 *
 *      // Ask Noptin to fire the hook in in the future.
 *      schedule_noptin_background_action( noptin_string_to_timestamp( '+1 day' ), 'log_name_after_a_day', 'Brian');
 * ```
 *
 * @since 1.2.7
 *
 * @param int    $timestamp (required) The Unix timestamp representing the date
 *                          you want the action to run. Default: none.
 * @param string $hook      (required) Name of the action hook. Default: none.
 * @param mixed  ...$arg    Optional. Additional arguments to pass to callbacks when the hook triggers. Default none.
 */
function schedule_noptin_background_action( $timestamp, $hook, ...$args ) {
	return create_noptin_background_task(
		array(
			'hook'           => $hook,
			'args'           => $args,
			'date_scheduled' => $timestamp,
		)
	);
}

/**
 * Schedule an action to run repeatedly with a specified interval in seconds.
 *
 * This is similar to `schedule_noptin_background_action()` except that the
 * background task fires repeatedly.
 *
 * You can pass extra arguments to the hooks, much like you can with `do_action()`.
 *
 * Example usage:
 *
 *     // The action callback function.
 *     function log_name( $name ) {
 *         // Log the name.
 *         log_noptin_message( $name, 'notice' );
 *     }
 *     add_action( 'log_name_every_day', 'log_name', 10, 1 );
 *
 *      // Ask Noptin to fire the hook every x seconds from tomorrow.
 *      schedule_noptin_background_action( DAY_IN_SECONDS, noptin_string_to_timestamp( '+1 day' ), 'log_name_every_day', 'Brian');
 *
 * @since 1.2.7
 *
 * @param int    $interval  (required) How long ( in seconds ) to wait between runs. Default: none.
 * @param int    $timestamp (required) The Unix timestamp representing the date you
 *                          want the action to run for the first time. Default: none.
 * @param string $hook       (required) Name of the action hook. Default: none.
 * @param mixed  ...$args   Optional. Additional arguments to pass to callbacks when the hook triggers. Default none.
 */
function schedule_noptin_recurring_background_action( $interval, $timestamp, $hook, ...$args ) {
	return create_noptin_background_task(
		array(
			'interval'       => $interval,
			'hook'           => $hook,
			'args'           => $args,
			'date_scheduled' => $timestamp,
		)
	);
}

/**
 * Is built with Elementor.
 *
 * Check whether the post was built with Elementor.
 *
 * @since 1.3.2
 *
 * @param int $post_id Post ID.
 *
 * @return bool Whether the post was built with Elementor.
 */
function noptin_is_page_built_with_elementor( $post_id ) {
	return (bool) get_post_meta( $post_id, '_elementor_edit_mode', true );
}

/**
 * Pretty prints a variable's data.
 *
 * @since 1.3.3
 *
 * @param mixed $data The data to print.
 */
function noptin_dump( $data ) {

	if ( 1 < func_num_args() ) {
		$data = func_get_args();
	}

	// phpcs:disable WordPress.PHP.DevelopmentFunctions
	echo '<pre>';
	var_dump( $data );
	echo '<br /><code>';
	echo esc_html( implode( "\n &gt;&gt;&nbsp;", array_reverse( wp_debug_backtrace_summary( null, 0, false ) ) ) );
	echo '</code></pre>';
	// phpcs:enable WordPress.PHP.DevelopmentFunctions
}

/**
 *  Checks whether we should verify nonces when processing subscription forms.
 *
 * @since 1.3.3
 * @return bool
 */
function noptin_verify_subscription_nonces() {
	return apply_filters( 'noptin_verify_nonce', NOPTIN_VERIFY_NONCE );
}

/**
 * Returns an array of connection providers.
 *
 * @since 1.5.1
 * @ignore
 * @deprecated 1.11.2
 * @return Noptin_Connection_Provider[]
 */
function get_noptin_connection_providers() {
	return apply_filters( 'noptin_connection_providers', array() );
}

/**
 * Returns an array of premium addons.
 *
 * @since 1.11.2
 * @ignore
 * @return array
 */
function noptin_premium_addons() {
	return apply_filters( 'noptin_premium_addons', array() );
}

/**
 * Returns the usage mode.
 *
 * @return string crm | standalone | full
 */
function noptin_get_usage_mode() {
	return get_noptin_option( 'usage_mode', 'full' );
}

/**
 * Checks whether or not to upsell integrations.
 *
 * @since 1.9.0
 * @ignore
 * @return bool
 */
function noptin_upsell_integrations() {
	$upsell = 'standalone' !== noptin_get_usage_mode();
	return apply_filters( 'noptin_upsell_integrations', $upsell && ! noptin_has_alk() );
}

/**
 * Retrieves an upsell URL.
 *
 * @since 1.9.0
 * @param string $url The URL to redirect to.
 * @param string $utm_source The utm source e.g Noptin Plugin Dashboard.
 * @param string $utm_medium The utm medium e.g Automated Emails.
 * @param string $utm_campaign The utm campaign e.g New Post Notification.
 * @ignore
 * @return string
 */
function noptin_get_upsell_url( $url, $utm_campaign, $utm_medium, $utm_source = 'Noptin Plugin Dashboard' ) {
	$screen_id = false;

	if ( is_admin() && function_exists( 'get_current_screen' ) && get_current_screen() && get_current_screen()->id ) {
		$screen_id = get_current_screen()->id;
	}

	// Check the URL begins with http.
	if ( 0 !== strpos( $url, 'http' ) ) {
		$url = 'https://noptin.com/' . ltrim( $url, '/' );
	}

	return add_query_arg(
		rawurlencode_deep(
			array_filter(
				array(
					'utm_medium'   => $utm_medium,
					'utm_campaign' => $utm_campaign,
					'utm_term'     => $screen_id ? $screen_id : get_home_url(),
					'utm_source'   => $utm_source,
				)
			)
		),
		$url
	);
}

/**
 * Retrieves an upsell URL.
 *
 * @since 1.9.0
 * @param string $path The path to redirect to.
 * @param string $utm_campaign The utm campaign e.g New Post Notification.
 * @ignore
 * @return string
 */
function noptin_get_guide_url( $utm_campaign, $path = '' ) {
	$path = 'guide/' . ltrim( $path, '/' );
	return noptin_get_upsell_url( $path, $utm_campaign, 'Documentation' );
}

/**
 * Applies Noptin merge tags.
 *
 * Noptin uses a fast logic-less templating engine to parse merge tags
 * and insert them into content.
 *
 * @param string $content
 * @param array $merge_tags
 * @param bool $strict
 * @param bool $strip_missing
 * @since 1.5.1
 * @return string
 */
function add_noptin_merge_tags( $content, $merge_tags, $strict = true, $strip_missing = true ) {

	$merge_tags     = $strict ? noptin_clean( $merge_tags ) : wp_kses_post_deep( $merge_tags );
	$all_merge_tags = flatten_noptin_array( $merge_tags );

	// Handle conditions.
	preg_match_all( '/\[\[#(\w*)\]\](.*?)\[\[\/\1\]\]/s', $content, $matches );

	if ( ! empty( $matches ) ) {
		foreach ( $matches[1] as $i => $match ) {
			if ( empty( $all_merge_tags[ $match ] ) ) {
				$content = str_replace( $matches[0][ $i ], '', $content );
			} else {
				$array       = array();
				$multi_array = array();

				foreach ( $all_merge_tags as $key => $value ) {
					if ( false !== strpos( $key, $match ) ) {
						$key = str_replace( $match . '.', '', $key );

						if ( is_numeric( $key ) ) {
							$array[] = $value;
						} else {
							$multi_array[ $key ] = $value;
						}
					}
				}

				// Fetched matched.
				$matched = $matches[2][ $i ];

				// Handle numeric arrays.
				if ( isset( $array[0] ) && is_scalar( $array[0] ) ) {
					$array   = '<ul><li>' . implode( '</li><li>', $array ) . '</li></ul>';
					$matched = str_replace( '[[.]]', $array, $matched );
				} else {
					$matched = add_noptin_merge_tags( $matched, $multi_array, $strict, false );
				}

				$content = str_replace( $matches[0][ $i ], $matched, $content );
			}
		}
	}

	// Replace all available tags with their values.
	foreach ( $all_merge_tags as $key => $value ) {
		if ( is_scalar( $value ) ) {
			$content = str_ireplace( "[[$key]]", $value, $content );
		}
	}

	// Remove unavailable tags.
	if ( $strip_missing ) {
		$content = preg_replace( '/\[\[[\w\.]+\]\]/', '', $content );
	}

	$content = preg_replace( '/ +([,.!])/s', '$1', $content );

	return $content;
}

/**
 * Flattens a multi-dimensional array containing merge tags.
 *
 *
 * @param array $array
 * @param string $prefix
 * @since 1.5.1
 * @return string[]
 */
function flatten_noptin_array( $array, $prefix = '' ) {
	$result = array();

	foreach ( $array as $key => $value ) {
		$_prefix = '' === $prefix ? "$key" : "$prefix.$key";

		$result[ $_prefix ] = 1;

		if ( is_array( $value ) ) {
			$result = array_merge( $result, flatten_noptin_array( $value, $_prefix ) );
		} elseif ( is_object( $value ) ) {
			$result = array_merge( $result, flatten_noptin_array( get_object_vars( $value ), $_prefix ) );
		} else {
			if ( false === $value ) {
				$value = __( 'No', 'newsletter-optin-box' );
			}

			if ( true === $value ) {
				$value = __( 'Yes', 'newsletter-optin-box' );
			}

			$result[ $_prefix ] = $value;

			if ( strpos( $_prefix, '.0' ) !== false ) {
				$result[ str_replace( '.0', '', $_prefix ) ] = $value;
			}
		}
	}

	return $result;
}

/**
 * Sanitizes booleans.
 *
 * @param mixed $var Data to sanitize.
 * @since 1.5.5
 * @return mixed
 */
function noptin_sanitize_booleans( $var ) {

	if ( 'true' === $var ) {
		return true;
	}

	if ( 'false' === $var ) {
		return false;
	}

	return $var;
}

/**
 * Get current URL (full)
 *
 * @since 1.6.2
 * @return string
 */
function noptin_get_request_url() {
	/**@var wp $wp */
	global $wp;

	// Get requested url from global $wp object.
	$site_request_uri = $wp->request;

	// Fix for IIS servers using index.php in the URL.
	if ( false !== stripos( $_SERVER['REQUEST_URI'], '/index.php/' . $site_request_uri ) ) {
		$site_request_uri = 'index.php/' . $site_request_uri;
	}

	// Concatenate request url to home url.
	$url = home_url( $site_request_uri );
	$url = trailingslashit( $url );

	return esc_url_raw( $url );
}

/**
 * Get current URL path.
 *
 * @since 1.6.2
 * @return string
 */
function noptin_get_request_path() {
	return $_SERVER['REQUEST_URI'];
}

/**
 * Get a specific key of an array without needing to check if that key exists.
 *
 * Provide a default value if you want to return a specific value if the key is not set.
 *
 * @since  1.6.2
 *
 * @param array  $array   Array from which the key's value should be retrieved.
 * @param string $key    Name of the key to be retrieved.
 * @param string $default Optional. Value that should be returned if the key is not set or empty. Defaults to null.
 *
 * @return null|string|mixed The value
 */
function noptin_array_value( $array, $key, $default = '' ) {

	if ( ! is_array( $array ) && ! ( is_object( $array ) && $array instanceof ArrayAccess ) ) {
		return $default;
	}

	if ( isset( $array[ $key ] ) ) {
		return $array[ $key ];
	}

	return $default;
}

/**
 * Checks if this is a preview request.
 *
 * @return bool
 */
function noptin_is_preview() {

	// Widget preview.
	if ( ! empty( $_GET['legacy-widget-preview'] ) || defined( 'IS_NOPTIN_PREVIEW' ) || ( ! empty( $GLOBALS['wp']->query_vars['rest_route'] ) && false !== strpos( $GLOBALS['wp']->query_vars['rest_route'], 'noptin_widget_premade' ) ) ) {
		return true;
	}

	// Divi preview.
	if ( isset( $_REQUEST['et_fb'] ) || isset( $_REQUEST['et_pb_preview'] ) ) {
		return true;
	}

	// Beaver builder.
	if ( isset( $_REQUEST['fl_builder'] ) ) {
		return true;
	}

	// Elementor builder.
	if ( isset( $_REQUEST['elementor-preview'] ) || ( is_admin() && isset( $_REQUEST['action'] ) && 'elementor' === $_REQUEST['action'] ) || ( isset( $_REQUEST['action'] ) && 'elementor_ajax' === $_REQUEST['action'] ) ) {
		return true;
	}

	// Siteorigin preview.
	if ( ! empty( $_REQUEST['siteorigin_panels_live_editor'] ) ) {
		return true;
	}

	// Cornerstone preview.
	if ( ! empty( $_REQUEST['cornerstone_preview'] ) || 'cornerstone-endpoint' === basename( $_SERVER['REQUEST_URI'] ) ) {
		return true;
	}

	// Fusion builder preview.
	if ( ! empty( $_REQUEST['fb-edit'] ) || ! empty( $_REQUEST['fusion_load_nonce'] ) ) {
		return true;
	}

	// Oxygen preview.
	if ( ! empty( $_REQUEST['ct_builder'] ) || ( ! empty( $_REQUEST['action'] ) && ( 'oxy_render_' === substr( $_REQUEST['action'], 0, 11 ) || 'ct_render_' === substr( $_REQUEST['action'], 0, 10 ) ) ) ) {
		return true;
	}

	// Ninja forms preview.
	if ( isset( $_GET['nf_preview_form'] ) || isset( $_GET['nf_iframe'] ) ) {
		return true;
	}

	// Customizer preview.
	if ( is_customize_preview() ) {
		return true;
	}

	return apply_filters( 'noptin_is_preview', false );
}

/**
 * Checks if the site uses a supported multilingual plugin.
 *
 * @return bool
 */
function noptin_is_multilingual() {
	return apply_filters( 'noptin_is_multilingual', false );
}

/**
 * Returns an array of available languages.
 *
 * @return array|null
 */
function noptin_get_available_languages() {

	if ( ! noptin_is_multilingual() ) {
		return null;
	}

	return apply_filters( 'noptin_multilingual_active_languages', array() );
}

/**
 * Converts a language locale to a language slug.
 *
 * @param string $locale
 * @return string
 */
function noptin_convert_language_locale_to_slug( $locale ) {

	if ( empty( $locale ) ) {
		return '';
	}

	return apply_filters( 'noptin_convert_language_locale_to_slug', $locale );
}

/**
 * Returns the locale for a given post.
 *
 * @param int|WP_Post $post Post ID or post object.
 * @return string The post locale or empty string if not found.
 */
function noptin_get_post_locale( $post ) {

	if ( empty( $post ) ) {
		return '';
	}

	// Get post ID.
	$post_id = is_object( $post ) ? $post->ID : $post;

	// Get locale.
	return apply_filters( 'noptin_post_locale', '', $post_id );
}

/**
 * Formats a date for display.
 *
 * @param string $date_time.
 * @return string
 */
function noptin_format_date( $date_time ) {

	if ( empty( $date_time ) ) {
		return '&mdash;';
	}

	$timestamp = noptin_string_to_timestamp( $date_time );
	$current   = time() + ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
	$time_diff = $current - $timestamp;

	if ( $timestamp && $time_diff > 0 && $time_diff < DAY_IN_SECONDS ) {
		$relative = sprintf(
			/* translators: %s: Human-readable time difference. */
			__( '%s ago', 'newsletter-optin-box' ),
			human_time_diff( $timestamp, $current )
		);
	} else {
		$relative = date_i18n( get_option( 'date_format' ), $timestamp );
	}

	$date = esc_attr( date_i18n( 'Y/m/d g:i:s a', $timestamp ) );
	return "<abbr title='$date'>$relative<abbr>";
}

/**
 * Encrypts a text string.
 *
 * @param string $plaintext The plain text string to encrypt.
 * @return string
 */
function noptin_encrypt( $plaintext ) {

	$ivlen      = openssl_cipher_iv_length( 'AES-128-CBC' );
	$salt       = ( defined( 'AUTH_SALT' ) && AUTH_SALT ) ? AUTH_SALT : wp_salt(); // backwards compatibility.
	$iv         = substr( $salt, 0, $ivlen );
	$passphrase = defined( 'AUTH_KEY' ) ? AUTH_KEY : wp_salt( 'secure_auth' ); // Local doesn't set AUTH_KEY.

	// Encrypt then encode.
	$encoded = base64_encode( openssl_encrypt( $plaintext, 'AES-128-CBC', $passphrase, OPENSSL_RAW_DATA, $iv ) );

	// Make URL safe.
	return strtr( $encoded, '+/=', '._-' );
}

/**
 * Decrypts a text string.
 *
 * @param string $encoded The string to decode.
 * @return string
 */
function noptin_decrypt( $encoded ) {

	if ( empty( $encoded ) ) {
		return '';
	}

	if ( 0 === strpos( $encoded, 'v1:' ) ) {
		$packed = base64_decode( strtr( substr( $encoded, 3 ), '-_', '+/' ), true );

		if ( false === $packed || strlen( $packed ) <= 28 ) {
			return '';
		}

		$key    = hash_hmac( 'sha256', 'noptin-action-v1', wp_salt( 'auth' ), true );
		$result = openssl_decrypt( substr( $packed, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $packed, 0, 12 ), substr( $packed, 12, 16 ), 'noptin-action-v1' );
		return false === $result ? '' : $result;
	}

	if ( preg_match( '/^v[0-9]+:/', $encoded ) ) {
		return '';
	}

	// Decode.
	// @see noptin_encrypt()
	$decoded = base64_decode( strtr( $encoded, '._-', '+/=' ) );

	if ( empty( $decoded ) ) {
		return '';
	}

	// Prepare args.
	$ivlen      = openssl_cipher_iv_length( 'AES-128-CBC' );
	$salt       = ( defined( 'AUTH_SALT' ) && AUTH_SALT ) ? AUTH_SALT : wp_salt(); // backwards compatibility.
	$iv         = substr( $salt, 0, $ivlen );
	$passphrase = defined( 'AUTH_KEY' ) ? AUTH_KEY : wp_salt( 'secure_auth' ); // Local doesn't set AUTH_KEY.

	$result = openssl_decrypt( $decoded, 'AES-128-CBC', $passphrase, OPENSSL_RAW_DATA, $iv );
	return false === $result ? '' : $result;
}

/**
 * Encrypt and authenticate a new action payload, independently of legacy ciphertexts.
 *
 * @param array $data Recipient data including the intended noptin_ns action.
 * @return string Versioned, URL-safe authenticated token.
 */
function noptin_encrypt_action_data( $data ) {
	$key        = hash_hmac( 'sha256', 'noptin-action-v1', wp_salt( 'auth' ), true );
	$iv         = random_bytes( 12 );
	$tag        = '';
	$ciphertext = openssl_encrypt( wp_json_encode( $data ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'noptin-action-v1' );
	if ( false === $ciphertext ) {
		throw new RuntimeException( 'Could not encrypt the Noptin action link.' );
	}
	return 'v1:' . rtrim( strtr( base64_encode( $iv . $tag . $ciphertext ), '+/', '-_' ), '=' );
}

/**
 * Limit length of a string.
 *
 * @param  string  $string string to limit.
 * @param  integer $limit Limit size in characters.
 * @return string
 */
function noptin_limit_length( $string, $limit ) {

	if ( empty( $limit ) || empty( $string ) || ! is_string( $string ) ) {
		return $string;
	}

	$str_limit = $limit - 3;

	if ( function_exists( 'mb_strimwidth' ) ) {
		if ( mb_strlen( $string ) > $limit ) {
			$string = mb_strimwidth( $string, 0, $str_limit ) . '...';
		}
	} elseif ( strlen( $string ) > $limit ) {
			$string = substr( $string, 0, $str_limit ) . '...';
	}
	return $string;
}

/**
 * Retrieves a post's excerpt.
 *
 * @param  WP_Post $post
 * @param  integer $limit Optional character limit.
 * @return string
 */
function noptin_get_post_excerpt( $post, $limit = 0 ) {

	// Remove read_more string.
	add_filter( 'excerpt_more', '__return_empty_string', 100000 );

	// Prevent wp_rss_aggregator from appending the feed name to excerpts.
	$wp_rss_aggregator_fix = has_filter( 'get_the_excerpt', 'mdwp_MarkdownPost' );

	if ( false !== $wp_rss_aggregator_fix ) {
		remove_filter( 'get_the_excerpt', 'mdwp_MarkdownPost', $wp_rss_aggregator_fix );
	}

	// Generate excerpt.
	$post_excerpt = wp_strip_all_tags( get_the_excerpt( $post ) );

	if ( false !== $wp_rss_aggregator_fix ) {
		add_filter( 'get_the_excerpt', 'mdwp_MarkdownPost', $wp_rss_aggregator_fix );
	}

	remove_filter( 'excerpt_more', '__return_empty_string', 100000 );

	return noptin_limit_length( $post_excerpt, $limit );
}

/**
 * Escapes content with support for svg
 *
 * @param  string $content
 * @since  1.7.0
 */
function noptin_kses_post_e( $content ) {

	echo wp_kses(
		$content,
		array_merge(
			wp_kses_allowed_html( 'post' ),
			array(
				'svg'   => array(
					'class'           => true,
					'aria-hidden'     => true,
					'aria-labelledby' => true,
					'role'            => true,
					'xmlns'           => true,
					'xmlns:xlink'     => true,
					'xml:space'       => true,
					'y'               => true,
					'x'               => true,
					'width'           => true,
					'height'          => true,
					'viewbox'         => true,
					'version'         => true,
					'fill'            => true,
				),
				'g'     => array( 'fill' => true ),
				'title' => array( 'title' => true ),
				'path'  => array(
					'd'    => true,
					'fill' => true,
				),
			)
		)
	);
}

/**
 * Returns the current user's logged in status.
 *
 * @return string
 */
function noptin_get_user_logged_in_status() {

	if ( get_current_user_id() > 0 ) {
		return 'yes';
	}

	return 'no';
}

/**
 * Checks if a given WP User is unsubscribed.
 *
 * @since 1.7.0
 * @param int $user_id
 * @return bool
 */
function noptin_is_wp_user_unsubscribed( $user_id ) {
	$user = get_user_by( 'ID', $user_id );

	return $user ? noptin_is_email_unsubscribed( $user->user_email ) : false;
}

/**
 * Checks if a given email is unsubscribed.
 *
 * @since 1.9.0
 * @param string $email
 * @return bool
 */
function noptin_is_email_unsubscribed( $email ) {

	// Abort if not a valid email.
	if ( ! is_string( $email ) || ! is_email( $email ) ) {
		return false;
	}

	// Subscriber consent is authoritative; account meta can outlive an email change or resubscription.
	$subscriber = noptin_get_subscriber( $email );

	// If the subscriber is unsubscribed, abort.
	if ( $subscriber->exists() && ! $subscriber->is_active() ) {
		return true;
	}

	return apply_filters( 'noptin_is_email_unsubscribed', false, $email );
}

/**
 * Converts newlines to an array of options.
 *
 * @since 1.7.4
 * @param string $text
 * @return array
 */
function noptin_newslines_to_array( $text ) {

	if ( is_array( $text ) ) {
		return $text;
	}

	$options = array();

	// Split by newlines.
	foreach ( preg_split( "/\r\n|\n|\r/", $text ) as $option ) {

		// Trim the option.
		$option = trim( $option );

		// Value and label can be separated by a pipe.
		if ( strpos( $option, '|' ) !== false ) {
			list( $value, $label )     = explode( '|', $option, 2 );
			$options[ trim( $value ) ] = wp_strip_all_tags( trim( $label ) );
			continue;
		}

		$options[ $option ] = wp_strip_all_tags( $option );
	}

	return $options;
}

/**
 * Checks if a number is even.
 *
 * @since 1.7.5
 * @param int $number
 * @return bool
 */
function noptin_is_even( $number ) {
	return 0 === $number || 0 === $number % 2;
}

/**
 * Returns the default conditional logic.
 *
 * @since 1.8.0
 * @return array
 */
function noptin_get_default_conditional_logic() {
	return array(
		'enabled' => false,
		'action'  => 'allow',
		'type'    => 'all',
		'rules'   => array(),
	);
}

/**
 * Returns the comparisons available for conditional logic.
 *
 * @since 1.9.0
 * @return array
 */
function noptin_get_conditional_logic_comparisons() {
	return array(
		'is'               => array(
			'type' => 'any',
			'name' => __( 'is', 'newsletter-optin-box' ),
		),
		'is_not'           => array(
			'type' => 'any',
			'name' => __( 'is not', 'newsletter-optin-box' ),
		),
		'contains'         => array(
			'type' => 'string',
			'name' => __( 'contains', 'newsletter-optin-box' ),
		),
		'does_not_contain' => array(
			'type' => 'string',
			'name' => __( 'does not contain', 'newsletter-optin-box' ),
		),
		'begins_with'      => array(
			'type' => 'string',
			'name' => __( 'begins with', 'newsletter-optin-box' ),
		),
		'ends_with'        => array(
			'type' => 'string',
			'name' => __( 'ends with', 'newsletter-optin-box' ),
		),
		'is_empty'         => array(
			'type' => 'any',
			'name' => __( 'is empty', 'newsletter-optin-box' ),
		),
		'is_not_empty'     => array(
			'type' => 'any',
			'name' => __( 'is not empty', 'newsletter-optin-box' ),
		),
		'is_greater_than'  => array(
			'type' => 'number',
			'name' => __( 'is greater than', 'newsletter-optin-box' ),
		),
		'is_less_than'     => array(
			'type' => 'number',
			'name' => __( 'is less than', 'newsletter-optin-box' ),
		),
		'is_between'       => array(
			'type' => 'number',
			'name' => __( 'is between', 'newsletter-optin-box' ),
		),
		'is_before'        => array(
			'type' => 'date',
			'name' => __( 'is before', 'newsletter-optin-box' ),
		),
		'is_after'         => array(
			'type' => 'date',
			'name' => __( 'is after', 'newsletter-optin-box' ),
		),
		'is_date_between'  => array(
			'type' => 'date',
			'name' => __( 'is between', 'newsletter-optin-box' ),
		),
	);
}

/**
 * Checks if a string has another string.
 *
 * @param array $first_string
 * @param array $second_string
 */
function noptin_array_string_has( $haystack, $needle ) {
	$needle   = noptin_parse_list( $needle, true );
	$haystack = noptin_parse_list( $haystack, true );

	return ! empty( array_intersect( $needle, $haystack ) );
}

/**
 * Checks if a string matches.
 *
 * @param array $first_string
 * @param array $second_string
 */
function noptin_array_string_match( $haystack, $needle ) {
	if ( empty( $haystack ) || empty( $needle ) ) {
		return $haystack === $needle;
	}

	$needle   = noptin_parse_list( $needle, true );
	$haystack = noptin_parse_list( $haystack, true );

	if ( count( $haystack ) !== count( $needle ) ) {
		return false;
	}

	return empty( array_diff( $haystack, $needle ) )
		&& empty( array_diff( $needle, $haystack ) );
}

/**
 * Checks if a given condition is valid.
 *
 * @param string $current_value The current value.
 * @param string $condition_value The condition value.
 * @param string $comparison The comparison to use.
 * @since 1.9.0
 * @return bool
 */
function noptin_is_conditional_logic_met( $current_value, $condition_value, $comparison ) {
	// Malformed imported settings must not become "Array", throw, or match a rule.
	if ( ( ! is_scalar( $current_value ) && null !== $current_value ) || ( ! is_scalar( $condition_value ) && null !== $condition_value ) ) {
		return false;
	}

	// Convert to strings.
	$current_value   = trim( strtolower( (string) $current_value ) );
	$condition_value = trim( strtolower( (string) $condition_value ) );

	// Treat trailing path slashes as equivalent when comparing two HTTP URLs.
	if ( preg_match( '#^https?://#', $current_value ) && preg_match( '#^https?://#', $condition_value ) ) {
		$current_value   = preg_replace( '~/+(?=([?#]|$))~', '', $current_value );
		$condition_value = preg_replace( '~/+(?=([?#]|$))~', '', $condition_value );
	}

	switch ( $comparison ) {
		case 'is':
			return $current_value === $condition_value || noptin_array_string_match( $current_value, $condition_value );

		case 'is_not':
			return ! noptin_is_conditional_logic_met( $current_value, $condition_value, 'is' );

		case 'contains':
			if ( '' === $condition_value ) {
				return false;
			}

			return false !== strpos( $current_value, $condition_value ) || noptin_array_string_has( $current_value, $condition_value );

		case 'does_not_contain':
			return ! noptin_is_conditional_logic_met( $current_value, $condition_value, 'contains' );

		case 'begins_with':
			return '' !== $condition_value && 0 === strpos( $current_value, $condition_value );

		case 'ends_with':
			return '' !== $condition_value && substr( $current_value, - strlen( $condition_value ) ) === $condition_value;

		case 'is_empty':
			return '' === $current_value;

		case 'is_not_empty':
			return '' !== $current_value;

		case 'is_greater_than':
			return is_numeric( $current_value ) && is_numeric( $condition_value ) && floatval( $current_value ) > floatval( $condition_value );

		case 'is_less_than':
			return is_numeric( $current_value ) && is_numeric( $condition_value ) && floatval( $current_value ) < floatval( $condition_value );

		case 'is_between':
			$condition_value = '0' === $condition_value ? array( '0' ) : noptin_parse_list( $condition_value );
			if ( ! is_numeric( $current_value ) || empty( $condition_value ) || count( $condition_value ) > 2 || ! is_numeric( $condition_value[0] ) || ( isset( $condition_value[1] ) && ! is_numeric( $condition_value[1] ) ) ) {
				return false;
			}
			$first_value     = floatval( $condition_value[0] );
			$second_value    = isset( $condition_value[1] ) ? floatval( $condition_value[1] ) : $first_value;

			return floatval( $current_value ) >= $first_value && floatval( $current_value ) <= $second_value;

		case 'is_before':
			$current_value   = noptin_string_to_timestamp( $current_value );
			$condition_value = noptin_string_to_timestamp( $condition_value );
			return false !== $current_value && false !== $condition_value && $current_value < $condition_value;

		case 'is_after':
			$current_value   = noptin_string_to_timestamp( $current_value );
			$condition_value = noptin_string_to_timestamp( $condition_value );
			return false !== $current_value && false !== $condition_value && $current_value > $condition_value;

		case 'is_date_between':
			$condition_value = noptin_parse_list( $condition_value );
			if ( empty( $condition_value ) || count( $condition_value ) > 2 ) {
				return false;
			}
			$first_value     = noptin_string_to_timestamp( $condition_value[0] );
			$second_value    = isset( $condition_value[1] ) ? noptin_string_to_timestamp( $condition_value[1] ) : $first_value;

			$current_value = noptin_string_to_timestamp( $current_value );
			return false !== $current_value && false !== $first_value && false !== $second_value && $current_value >= $first_value && $current_value <= $second_value;
	}

	return false;
}

/**
 * Formats conditional logic for display.
 *
 * @param array $conditional_logic
 * @param array $smart_tags
 * @since 1.8.0
 * @return array
 */
function noptin_prepare_conditional_logic_for_display( $conditional_logic, $smart_tags = array() ) {

	// Abort if no conditional logic is set.
	if ( empty( $conditional_logic['enabled'] ) || empty( $conditional_logic['rules'] ) ) {
		return array();
	}

	// Retrieve the conditional logic.
	$rules       = array();
	$comparisons = wp_list_pluck( noptin_get_conditional_logic_comparisons(), 'name' );

	// Loop through each rule.
	foreach ( $conditional_logic['rules'] as $rule ) {
		if ( empty( $rule['type'] ) || empty( $rule['condition'] ) ) {
			continue;
		}

		$condition = \Hizzle\Noptin\Core\Dynamic_Content_Tags::search( $rule['type'], $smart_tags );

		if ( empty( $condition ) ) {
			$condition = array(
				'description'       => '[[' . $rule['type'] . ']]',
				'conditional_logic' => 'string',
			);
		}

		$label     = isset( $condition['label'] ) ? $condition['label'] : $condition['description'];
		$value     = isset( $rule['value'] ) ? $rule['value'] : '';
		$data_type = isset( $condition['conditional_logic'] ) ? $condition['conditional_logic'] : false;

		// Add group to label.
		if ( ! empty( $condition['group'] ) && __( 'General', 'newsletter-optin-box' ) !== $condition['group'] ) {
			$label = sprintf( '<code>%s >> %s</code>', $condition['group'], $label );
		}

		// Rules that don't need a value.
		if ( in_array( $rule['condition'], array( 'is_empty', 'is_not_empty' ), true ) ) {
			$rules[] = sprintf(
				'%s %s',
				wp_kses_post( $label ),
				sanitize_text_field( $comparisons[ $rule['condition'] ] )
			);

			continue;
		}

		if ( 'number' === $data_type ) {
			if ( 'is_between' === $rule['condition'] ) {
				$value = noptin_parse_list( $value );
				$value = sprintf(
					// translators: %s is a number.
					_x( '%1$s and %2$s', 'number range', 'newsletter-optin-box' ),
					floatval( $value[0] ),
					isset( $value[1] ) ? floatval( $value[1] ) : floatval( $value[0] )
				);
			} else {
				$value = floatval( $value );
			}
		} elseif ( 'date' === $data_type ) {
			if ( 'is_date_between' === $rule['condition'] ) {
				$value = noptin_parse_list( $value );
				$value = sprintf(
					// translators: %s is a date.
					_x( '%1$s and %2$s', 'date range', 'newsletter-optin-box' ),
					gmdate( 'Y-m-d', noptin_string_to_timestamp( $value[0] ) ),
					isset( $value[1] ) ? gmdate( 'Y-m-d', noptin_string_to_timestamp( $value[1] ) ) : gmdate( 'Y-m-d', noptin_string_to_timestamp( $value[0] ) )
				);
			} else {
				$value = gmdate( 'Y-m-d', noptin_string_to_timestamp( $value ) );
			}
		} elseif ( isset( $condition['options'] ) ) {
			if ( is_callable( $condition['options'] ) ) {
				$options = call_user_func( $condition['options'] );
			} else {
				$options = $condition['options'];
			}

			if ( isset( $options[ $value ] ) ) {
				$value = $options[ $value ];
			}
		}

		if ( isset( $comparisons[ $rule['condition'] ] ) ) {
			$rules[] = sprintf(
				'%s %s <code>%s</code>',
				wp_kses_post( $label ),
				sanitize_text_field( $comparisons[ $rule['condition'] ] ),
				sanitize_text_field( $value )
			);
		}
	}

	if ( 'any' === $conditional_logic['type'] ) {
		$rules = implode( ' ' . __( 'OR', 'newsletter-optin-box' ) . ' ', $rules );
	} else {
		$rules = implode( ' ' . __( 'AND', 'newsletter-optin-box' ) . ' ', $rules );
	}

	if ( empty( $rules ) ) {
		return array();
	}

	return array(
		'enabled' => true,
		'action'  => $conditional_logic['action'],
		'rules'   => $rules,
	);
}

/**
 * Callback to sort arrays by name.
 *
 * @since 1.9.0
 * @param object $a
 * @param object $b
 * @return int
 */
function noptin_sort_by_name( $a, $b ) {
	return strcmp( $a->get_name(), $b->get_name() );
}

/**
 * Callback to sort arrays by time key.
 *
 * @since 2.0.0
 * @param array $a
 * @param array $b
 * @return int
 */
function noptin_sort_by_time_key( $a, $b ) {
	if ( $a['time'] > $b['time'] ) {
		return 1;
	} elseif ( $a['time'] < $b['time'] ) {
		return -1;
	}

	return 0;
}

/**
 * Build a merge tag pattern with named captures for the tag name and attributes.
 * The [[ and ]] pair also matches its paired decimal HTML entities.
 *
 * @param string   $opening_tag  Opening delimiter.
 * @param string   $closing_tag  Closing delimiter.
 * @param string[] $allowed_tags Optional outer names. Quoted values may contain nested tags in this mode.
 * @return string
 */
function noptin_get_merge_tag_regex( $opening_tag, $closing_tag, $allowed_tags = array() ) {
	if ( $allowed_tags ) {
		// Like WordPress shortcodes, treat names as literal alternatives, never regex fragments.
		$names = array();
		foreach ( $allowed_tags as $tag ) {
			if ( is_string( $tag ) && '' !== $tag ) {
				$names[] = preg_quote( $tag, '/' );
			}
		}

		if ( ! $names ) {
			return '/(?!)/';
		}

		$pairs = array( preg_quote( $opening_tag, '/' ) => preg_quote( $closing_tag, '/' ) );
		if ( '[[' === $opening_tag && ']]' === $closing_tag ) {
			$pairs['&#91;&#91;'] = '&#93;&#93;';
		}

		// Only a complete inner tag may cross a delimiter inside a quoted attribute.
		$boundary = implode( '|', array_merge( array_keys( $pairs ), array_values( $pairs ) ) );
		$char     = '(?:(?!' . $boundary . ').)';
		$nested   = array();
		foreach ( $pairs as $open => $close ) {
			$nested[] = $open . '[\w.\/-]++(?: ' . $char . '++)?' . $close;
		}

		$quotes = array(
			'(?:"|&(?:quot|#(?:0*34|x0*22));|\\\\u0022)',
			'(?:\'|&(?:apos|#(?:0*39|x0*27));|\\\\u0027)',
		);
		$values = array();
		foreach ( $quotes as $quote ) {
			$values[] = $quote . '(?:(?!' . $quote . ')' . $char . '|' . implode( '|', $nested ) . ')*+' . $quote;
		}
		$values[] = '(?:(?!' . implode( '|', $quotes ) . '|\s)' . $char . ')++';

		$name     = '(?P<name>' . implode( '|', $names ) . ')';
		$attrs    = '(?P<attributes>(?: +[\w-]+ *= *(?:' . implode( '|', $values ) . '))++ *)?';
		$patterns = array();
		foreach ( $pairs as $open => $close ) {
			$patterns[] = $open . $name . $attrs . $close;
		}

		return '/(?|' . implode( '|', $patterns ) . ')/i';
	}

	$name = '(?P<name>[\\]?\w[\w\.\/-]*\w)';
	if ( '[[' !== $opening_tag || ']]' !== $closing_tag ) {
		$open  = preg_quote( $opening_tag, '/' );
		$close = preg_quote( $closing_tag, '/' );
		return '/' . $open . $name . '(?P<attributes> (?:(?!' . $open . '|' . $close . ').)++)?' . $close . '/';
	}

	// A literal child resolves before its parent. In the other direction a complete
	// encoded pair inside a literal attribute is data (for example, a default value).
	$char    = '(?:(?!\[\[|\]\]|&#91;&#91;|&#93;&#93;).)';
	$data    = '&#91;&#91;(?:(?!\[\[|\]\]).)*&#93;&#93;';
	$literal = '\[\[' . $name . '(?P<attributes> (?:' . $char . '|' . $data . ')++)?\]\]';
	$encoded = '&#91;&#91;' . $name . '(?P<attributes> ' . $char . '++)?&#93;&#93;';

	// Branch reset keeps name and attributes at captures 1 and 2 for either pair.
	return '/(?|' . $literal . '|' . $encoded . ')/';
}

/**
 * Parse a merge tag match without decoding the surrounding content.
 *
 * @param array $matches            Matches from noptin_get_merge_tag_regex().
 * @param array $default_attributes Defaults overridden by explicit tag attributes.
 * @return array
 */
function noptin_parse_merge_tag_attributes( $matches, $default_attributes = array() ) {
	$attributes = $default_attributes;

	if ( isset( $matches[2] ) ) {
		// HTML and serialized block attributes can encode quotes. Decode only those
		// delimiters; encoded markup in a tag value must stay encoded.
		$attribute_string = preg_replace_callback(
			'/&(?:quot|apos|#(?:0*34|0*39|x0*22|x0*27));/i',
			static function ( $match ) {
				return html_entity_decode( $match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			},
			$matches[2]
		);

		// Decode only paired delimiters, never Unicode escapes inside an already quoted value.
		if ( false !== stripos( $attribute_string, '\u002' ) ) {
			$attribute_string = preg_replace_callback(
				'/"[^"]*"|\'[^\']*\'|=\s*\K(\\\\u002[27])(.*?)\1(?=\s|$)/i',
				static function ( $match ) {
					if ( ! isset( $match[1] ) ) {
						return $match[0];
					}
					$quote = '\u0022' === strtolower( $match[1] ) ? '"' : "'";
					return $quote . str_replace( $quote, esc_attr( $quote ), $match[2] ) . $quote;
				},
				$attribute_string
			);
		}
		$attributes = array_merge( $attributes, shortcode_parse_atts( $attribute_string ) );
	}

	return $attributes;
}

/**
 * Sanitize a merge tag.
 *
 * Strips all non-alphanumeric characters except underscores, hyphens, and dots.
 *
 * @since 1.10.1
 * @param string $tag
 * @return string
 */
function noptin_sanitize_merge_tag( $tag ) {
	$sanitized_key = strtolower( $tag );
	return preg_replace( '/[^a-z0-9_\/\-\.]/', '', $sanitized_key );
}

/**
 * Returns the automation rule being edited.
 *
 * @since 1.10.1
 * @return \Hizzle\Noptin\Automation_Rules\Automation_Rule
 */
function noptin_get_current_automation_rule() {

	// Automation rule edit page.
	if ( isset( $_GET['noptin_edit_automation_rule'] ) ) {
		return noptin_get_automation_rule( absint( $_GET['noptin_edit_automation_rule'] ) );
	}

	return noptin_get_automation_rule( 0 );
}

/**
 * Queries the automation rules database.
 *
 * @param array $args Query arguments.
 * @param string $return See Hizzle\Noptin\DB\Main::query for allowed values.
 * @return int|array|\Hizzle\Noptin\Automation_Rules\Automation_Rule[]|\Hizzle\Store\Query|WP_Error
 */
function noptin_get_automation_rules( $args = array(), $to_return = 'results' ) {
	return noptin()->db()->query( 'automation_rules', $args, $to_return );
}

/**
 * Fetch an automation rule by rule ID.
 *
 * @param int|\Hizzle\Noptin\Automation_Rules\Automation_Rule $automation_rule_id Automation Rule ID, or object.
 * @return \Hizzle\Noptin\Automation_Rules\Automation_Rule|WP_Error Automation Rule object if found, error object if not found.
 */
function noptin_get_automation_rule( $automation_rule_id = 0 ) {

	// If automation rule is already an automation rule object, return it.
	if ( $automation_rule_id instanceof \Hizzle\Noptin\Automation_Rules\Automation_Rule ) {
		return $automation_rule_id;
	}

	// Deprecated object.
	if ( $automation_rule_id instanceof Noptin_Automation_Rule ) {
		$automation_rule_id = $automation_rule_id->id;
	}

	if ( ! is_numeric( $automation_rule_id ) ) {
		noptin_error_log( $automation_rule_id );
		$automation_rule_id = 0;
	}

	return noptin()->db()->get( (int) $automation_rule_id, 'automation_rules' );
}

/**
 * Deletes an automation rule.
 *
 * @param int|\Hizzle\Noptin\Automation_Rules\Automation_Rule $automation_rule_id Automation Rule ID, or object.
 * @return bool|WP_Error True on success, error object on failure.
 */
function noptin_delete_automation_rule( $automation_rule_id ) {
	$automation_rule = noptin_get_automation_rule( $automation_rule_id );

	if ( ! is_wp_error( $automation_rule ) ) {
		return $automation_rule->delete();
	}

	return $automation_rule;
}

/**
 * Returns an array of WordPress user custom fields.
 *
 * @return array
 * @since 2.2.0
 */
function noptin_get_user_custom_fields() {
	return apply_filters( 'noptin_users_known_custom_fields', array() );
}

/**
 * Returns an array of WordPress post type custom fields.
 *
 * @param string $post_type
 * @return array
 * @since 2.2.0
 */
function noptin_get_post_type_custom_fields( $post_type ) {
	return apply_filters( 'noptin_post_types_known_custom_fields', array(), $post_type );
}

/**
 * Returns random background color.
 *
 * @return array
 * @since 2.2.0
 */
function noptin_get_random_background_color() {
	$red        = wp_rand( 150, 255 );
	$green      = wp_rand( 150, 255 );
	$blue       = wp_rand( 150, 255 );
	$background = sprintf(
		'%02x%02x%02x',
		$red,
		$green,
		$blue
	);

	$brightness = ( $red * 299 + $green * 587 + $blue * 114 ) / 1000;
	$foreground = $brightness > 128 ? '000000' : 'ffffff';

	return array( $background, $foreground );
}

/**
 * Implodes an array into a string.
 *
 * @param array $strings
 * @param string $glue
 */
function noptin_implode_and( $strings, $glue = ', ' ) {

	if ( empty( $strings ) || ! is_array( $strings ) ) {
		return '';
	}

	$last   = array_pop( $strings );
	$string = implode( $glue, $strings );

	if ( empty( $string ) ) {
		return $last;
	}

	return sprintf(
		// translators: %1$s is a string, %2$s is a string.
		__( '%1$s and %2$s', 'newsletter-optin-box' ),
		$string,
		$last
	);
}

/**
 * Prepares merge tags for use in JS.
 *
 * @param array $merge_tags
 * @return array
 */
function noptin_prepare_merge_tags_for_js( $merge_tags ) {

	if ( ! is_array( $merge_tags ) ) {
		return array();
	}

	$prepared = array();

	foreach ( $merge_tags as $key => $value ) {
		$prepared[ $key ] = $value;
		$block_settings   = is_array( $prepared[ $key ]['block']['settings'] ?? '' )
			? $prepared[ $key ]['block']['settings']
			: array();

		// Existing block settings are also attributes that can be used in a merge tag.
		$attributes = is_array( $prepared[ $key ]['attributes'] ?? '' )
			? array_merge( $block_settings, $prepared[ $key ]['attributes'] )
			: $block_settings;

		// All merge tags that can be empty support a default replacement value.
		if ( empty( $prepared[ $key ]['never_empty'] ) ) {
			$attributes = array_merge(
				array(
					'default' => array(
						'el'          => 'input',
						'type'        => 'text',
						'label'       => __( 'Default value', 'newsletter-optin-box' ),
						'description' => __( 'The value to use when this merge tag returns no value.', 'newsletter-optin-box' ),
						'default'     => '',
					),
				),
				$attributes
			);
		} else {
			unset( $attributes['default'] );
		}

		$prepared[ $key ]['attributes'] = $attributes;

		// Blocks use the same normalized schema as merge tags.
		if ( ! empty( $prepared[ $key ]['block'] ) && is_array( $prepared[ $key ]['block'] ) ) {
			$prepared[ $key ]['block']['settings'] = $attributes;
		}

		if ( empty( $prepared[ $key ]['group'] ) ) {
			$prepared[ $key ]['group'] = __( 'General', 'newsletter-optin-box' );
		}

		// If options is a callable, call it.
		if ( isset( $prepared[ $key ]['options'] ) && is_callable( $prepared[ $key ]['options'] ) ) {
			$prepared[ $key ]['options'] = call_user_func( $prepared[ $key ]['options'] );
		}

		// Remove callback.
		unset( $prepared[ $key ]['callback'] );
	}

	return $prepared;
}

/**
 * Runs daily maintenance tasks.
 *
 * @since 3.0.0
 */
function noptin_daily_maintenance() {

	// Delete old emails.
	\Hizzle\Noptin\Emails\Main::delete_old_emails();

	// Check license status.
	Noptin_COM::get_active_license_key( true );

	// Refresh integrations after 10 mins.
	if ( ! next_scheduled_noptin_background_action( 'noptin_refresh_integrations' ) ) {
		schedule_noptin_background_action( time() + 600, 'noptin_refresh_integrations' );
	}

	// Refresh email templates after 20 mins.
	if ( ! next_scheduled_noptin_background_action( 'noptin_refresh_email_templates' ) ) {
		schedule_noptin_background_action( time() + 1200, 'noptin_refresh_email_templates' );
	}
}

add_action( 'noptin_daily_maintenance', 'noptin_daily_maintenance' );

/**
 * Merges an array to another array at the specified key.
 *
 * @param array $original_array
 * @param array $new_array
 * @param string $key
 */
function noptin_array_merge_at_key( $original_array, $new_array, $key ) {

	if ( ! isset( $original_array[ $key ] ) ) {
		return array_merge( $original_array, $new_array );
	}

	$prepared = array();

	foreach ( $original_array as $original_key => $original_value ) {
		$prepared[ $original_key ] = $original_value;

		if ( $original_key === $key ) {
			$prepared = array_merge( $prepared, $new_array );
		}
	}

	return $prepared;
}

/**
 * Convert mysql datetime to PHP timestamp, forcing UTC. Wrapper for strtotime.
 *
 * Based on wc_string_to_timestamp().
 *
 * @since  3.0.0
 * @param  string   $time_string    Time string.
 * @param  int|null $from_timestamp Timestamp to convert from.
 * @return int
 */
function noptin_string_to_timestamp( $time_string, $from_timestamp = null ) {
	$time_string = $time_string ?? '';

	$original_timezone = date_default_timezone_get();

	// @codingStandardsIgnoreStart
	date_default_timezone_set( 'UTC' );

	if ( null === $from_timestamp ) {
		$next_timestamp = strtotime( $time_string );
	} else {
		$next_timestamp = strtotime( $time_string, $from_timestamp );
	}

	date_default_timezone_set( $original_timezone );
	// @codingStandardsIgnoreEnd

	return $next_timestamp;
}

/**
 * Returns the smallest registered image size that is at least 150px wide.
 *
 * @since 3.4.0
 * @return string Image size name
 */
function noptin_get_smallest_acceptable_image_size( $minimum_width = 150 ) {
	static $smallest_size_cache = array();

	if ( isset( $smallest_size_cache[ $minimum_width ] ) ) {
		return $smallest_size_cache[ $minimum_width ];
	}

	$smallest_width = PHP_INT_MAX;
	$smallest_size  = 'full';

	// Find smallest width >= 150px.
	foreach ( wp_get_registered_image_subsizes() as $size => $size_data ) {
		$width = absint( $size_data['width'] );

		if ( $width >= $minimum_width && $width < $smallest_width ) {
			$smallest_width = $width;
			$smallest_size  = $size;
		}
	}

	$smallest_size_cache[ $minimum_width ] = $smallest_size;

	return $smallest_size;
}

/**
 * Converts a time unit to seconds.
 *
 * @param string $unit
 * @return int|false
 */
function noptin_convert_time_unit_to_seconds( $unit ) {
	// Parse value and unit, e.g. "1hours", "30minutes"
	if ( preg_match( '/^(\d+)\s*(seconds?|minutes?|hours?|days?|weeks?|months?|years?)$/i', trim( $unit ), $matches ) ) {
		$value = (int) $matches[1];
		$unit  = strtolower( rtrim( $matches[2], 's' ) ); // normalize to singular

		switch ( $unit ) {
			case 'second':
				return $value;
			case 'minute':
				return $value * MINUTE_IN_SECONDS;
			case 'hour':
				return $value * HOUR_IN_SECONDS;
			case 'day':
				return $value * DAY_IN_SECONDS;
			case 'week':
				return $value * WEEK_IN_SECONDS;
			case 'month':
				return $value * 30 * DAY_IN_SECONDS;
			case 'year':
				return $value * YEAR_IN_SECONDS;
		}
	}

	return false;
}

/**
 * Logs a debugging message.
 *
 * @param string $log The message to log.
 * @param string|bool $title The title of the message, or pass false to disable the backtrace.
 * @param string $file The file from which the error was logged.
 * @param string $line The line that contains the error.
 * @param bool $exit Whether or not to exit function execution.
 */
function noptin_error_log( $log, $title = '', $file = '', $line = '', $exit = false ) {

	if ( true === apply_filters( 'noptin_error_log', true ) ) {

		// Ensure the log is a scalar.
		if ( ! is_scalar( $log ) ) {
			$log = print_r( $log, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		}

		// Add title.
		if ( ! empty( $title ) ) {
			$log  = $title . ' ' . trim( $log );
		}

		// Add the file to the label.
		if ( ! empty( $file ) ) {
			$log .= ' in ' . $file;
		}

		// Add the line number to the label.
		if ( ! empty( $line ) ) {
			$log .= ' on line ' . $line;
		}

		// Log the message.
		error_log( trim( $log ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		// ... and a backtrace.
		if ( false !== $title && false !== $file ) {
			error_log( 'Backtrace ' . wp_debug_backtrace_summary() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary
		}
	}

	// Maybe exit.
	if ( $exit ) {
		exit;
	}
}

/**
 * Formats an amount.
 *
 * @since 3.5.0
 * @return array
 */
function noptin_format_amount( $amount ) {
	$callback  = apply_filters( 'noptin_format_price_callback', null );

	if ( $callback && is_callable( $callback ) ) {
		return call_user_func( $callback, $amount );
	}

	return number_format_i18n( $amount, 2 );
}

/**
 * Adjusts the brightness of a hex color.
 *
 * @since 3.5.0
 * @param string $hex The hex color code (with or without #).
 * @param int $percent Positive to lighten, negative to darken (-100 to 100).
 * @return string The adjusted hex color.
 */
function noptin_adjust_color_brightness( $hex, $percent ) {
	// Remove # if present.
	$hex = ltrim( $hex, '#' );

	// Convert to RGB.
	if ( 3 === strlen( $hex ) ) {
		$r = hexdec( substr( $hex, 0, 1 ) . substr( $hex, 0, 1 ) );
		$g = hexdec( substr( $hex, 1, 1 ) . substr( $hex, 1, 1 ) );
		$b = hexdec( substr( $hex, 2, 1 ) . substr( $hex, 2, 1 ) );
	} else {
		$r = hexdec( substr( $hex, 0, 2 ) );
		$g = hexdec( substr( $hex, 2, 2 ) );
		$b = hexdec( substr( $hex, 4, 2 ) );
	}

	// Adjust brightness.
	$r = (int) max( 0, min( 255, $r + ( $r * $percent / 100 ) ) );
	$g = (int) max( 0, min( 255, $g + ( $g * $percent / 100 ) ) );
	$b = (int) max( 0, min( 255, $b + ( $b * $percent / 100 ) ) );

	// Convert back to hex.
	return '#' . str_pad( dechex( $r ), 2, '0', STR_PAD_LEFT ) .
		str_pad( dechex( $g ), 2, '0', STR_PAD_LEFT ) .
		str_pad( dechex( $b ), 2, '0', STR_PAD_LEFT );
}

/**
 * Converts a hex color to RGBA.
 *
 * @since 3.5.0
 * @param string $hex The hex color code (with or without #).
 * @param float $alpha The opacity (0 to 1).
 * @return string The RGBA color string.
 */
function noptin_hex_to_rgba( $hex, $alpha = 1 ) {
	// Remove # if present.
	$hex = ltrim( $hex, '#' );

	// Convert to RGB.
	if ( 3 === strlen( $hex ) ) {
		$r = hexdec( substr( $hex, 0, 1 ) . substr( $hex, 0, 1 ) );
		$g = hexdec( substr( $hex, 1, 1 ) . substr( $hex, 1, 1 ) );
		$b = hexdec( substr( $hex, 2, 1 ) . substr( $hex, 2, 1 ) );
	} else {
		$r = hexdec( substr( $hex, 0, 2 ) );
		$g = hexdec( substr( $hex, 2, 2 ) );
		$b = hexdec( substr( $hex, 4, 2 ) );
	}

	return "rgba($r, $g, $b, $alpha)";
}

/**
 * Returns the Noptin color scheme based on the brand color.
 *
 * @since 3.5.0
 * @return array Array of colors for use in templates.
 */
function noptin_get_color_scheme() {
	// Get the brand color from options, default to Dodger Blue.
	$color = get_noptin_option( 'brand_color', '#1a82e2' );

	// Ensure it's a valid hex color.
	if ( ! preg_match( '/^#[a-fA-F0-9]{6}$/', $color ) && ! preg_match( '/^#[a-fA-F0-9]{3}$/', $color ) ) {
		$color = '#1a82e2';
	}

	// Calculate related colors.
	$colors = array(
		'primary'        => $color,
		'primary_dark'   => noptin_adjust_color_brightness( $color, -15 ),
		'primary_light'  => noptin_adjust_color_brightness( $color, 10 ),
		'gradient_start' => $color,
		'gradient_end'   => noptin_adjust_color_brightness( $color, -15 ),
		'shadow_rgba'    => noptin_hex_to_rgba( $color, 0.4 ),
	);

	return apply_filters( 'noptin_color_scheme', $colors );
}

/**
 * Checks if this is a noptin test site.
 *
 * @return bool
 */
function is_noptin_test_site() {
	if ( 'noptin.test' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
		return true;
	}

	return defined( 'NOPTIN_IS_TESTING' ) && NOPTIN_IS_TESTING;
}

/**
 * Returns the inclusive Black Friday sale start in UTC.
 *
 * @return DateTimeImmutable Sunday before Thanksgiving at 10:00 UTC in the current year.
 */
function noptin_get_black_friday_sale_start() {
	$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

	return $now->modify( 'fourth thursday of november ' . $now->format( 'Y' ) )
		->modify( '-3 days' )
		->modify( '-14 hours' );
}

/**
 * Returns the exclusive Black Friday sale cutoff in UTC.
 *
 * @return DateTimeImmutable Friday after Cyber Monday at 00:00 UTC in the current year.
 */
function noptin_get_black_friday_sale_end() {
	$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

	return $now->modify( 'fourth thursday of november ' . $now->format( 'Y' ) )
		->modify( 'next monday' )
		->modify( '+4 days' )
		->setTime( 0, 0 );
}

/**
 * Checks if we should show black friday sale notice.
 *
 * @return bool
 */
function noptin_should_show_black_friday_sale_notice() {
	$is_test_site = is_noptin_test_site();

	if ( noptin_has_alk() && ! $is_test_site ) {
		return false;
	}

	// Skip staging, development, and local site copies.
	if ( 'production' !== wp_get_environment_type() && ! $is_test_site ) {
		return false;
	}

	$now   = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	$start = noptin_get_black_friday_sale_start();
	$end   = noptin_get_black_friday_sale_end();

	// Check whether the sale is active.
	$is_within_period = $now >= $start && $now < $end;

	return apply_filters( 'noptin_show_black_friday_sale_notice', $is_within_period );
}

/**
 * Attempts to raise the PHP timeout for time intensive processes.
 *
 * Only allows raising the existing limit and prevents lowering it.
 *
 * @param int $limit The time limit in seconds.
 */
function noptin_raise_time_limit( $limit = 0 ) {
	$limit              = (int) $limit;
	$max_execution_time = (int) ini_get( 'max_execution_time' );

	/*
	 * If the max execution time is already unlimited (zero), or if it exceeds or is equal to the proposed
	 * limit, there is no reason for us to make further changes (we never want to lower it).
	 */
	if ( 0 === $max_execution_time || ( $max_execution_time >= $limit && 0 !== $limit ) ) {
		return;
	}

	if ( function_exists( 'set_time_limit' ) && false === strpos( ini_get( 'disable_functions' ), 'set_time_limit' ) && ! ini_get( 'safe_mode' ) ) { // phpcs:ignore PHPCompatibility.IniDirectives.RemovedIniDirectives.safe_modeDeprecatedRemoved
		@set_time_limit( $limit ); // @codingStandardsIgnoreLine
	}
}

/**
 * Checks if memory is exceeded (more than 90% used)
 *
 * @return bool
 */
function noptin_memory_exceeded() {

	if ( function_exists( 'ini_get' ) ) {
		$memory_limit = ini_get( 'memory_limit' );
	} else {
		// Sensible default.
		$memory_limit = '128M';
	}

	if ( ! $memory_limit || -1 === intval( $memory_limit ) ) {
		// Unlimited, set to 32GB.
		$memory_limit = '32G';
	}

	$memory_limit   = wp_convert_hr_to_bytes( $memory_limit ) * 0.90;
	$current_memory = memory_get_usage( true );

	return apply_filters( 'noptin_memory_exceeded', $current_memory >= $memory_limit );
}

function noptin_add_block_editor_body_class( $classes ) {
	return $classes . ' block-editor-page is-fullscreen-mode';
}

/**
 * Normalizes a date string for comparison.
 *
 * @param string $value The date string.
 * @return string|null Normalized date in Ymd format or null if invalid.
 */
function noptin_normalize_date_for_comparison( $value ) {
	if ( is_array( $value ) || is_object( $value ) ) {
		return null;
	}

	$value = trim( (string) $value );

	if ( '' === $value ) {
		return null;
	}

	// Already normalized: 20260101.
	if ( preg_match( '/^\d{8}$/', $value ) ) {
		$year  = (int) substr( $value, 0, 4 );
		$month = (int) substr( $value, 4, 2 );
		$day   = (int) substr( $value, 6, 2 );

		return checkdate( $month, $day, $year ) ? $value : null;
	}

	// Common date formats: 2026-01-01, 2026/01/01, 01/01/2026.
	$formats = array(
		'Y-m-d',
		'Y/m/d',
		'm/d/Y',
		'd/m/Y',
		'M j, Y',
		'F j, Y',
	);

	foreach ( $formats as $format ) {
		$date = DateTime::createFromFormat( $format, $value );

		if ( $date instanceof DateTime ) {
			$errors = DateTime::getLastErrors();

			if ( empty( $errors['warning_count'] ) && empty( $errors['error_count'] ) ) {
				return $date->format( 'Ymd' );
			}
		}
	}

	return null;
}
