<?php

/**
 * Privacy data exporter for Noptin subscribers.
 *
 * @since   3.4.6
 * @package Noptin
 */

namespace Hizzle\Noptin\Subscribers;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy class.
 */
class Privacy {

	/**
	 * Constructor.
	 */
	public static function init() {
		// Register the privacy exporter.
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );

		// Register the privacy eraser.
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Registers the privacy exporter.
	 *
	 * @param array $exporters The registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['noptin'] = array(
			'exporter_friendly_name' => 'Noptin',
			'callback'               => array( __CLASS__, 'export_subscriber_data' ),
		);

		return $exporters;
	}

	/**
	 * Exports subscriber data.
	 *
	 * @param string $email_address The email address to export data for.
	 * @return array
	 */
	public static function export_subscriber_data( $email_address ) {
		// Subscriber lookup also accepts IDs and keys; privacy callbacks accept only email addresses.
		if ( ! is_string( $email_address ) || ! is_email( $email_address ) ) {
			return array( 'data' => array(), 'done' => true );
		}
		$subscriber = noptin_get_subscriber( $email_address );

		if ( ! $subscriber->exists() ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$data = array();

		foreach ( get_noptin_subscriber_smart_tags() as $smart_tag => $field ) {
			$value = $subscriber->get( $smart_tag );

			if ( is_bool( $value ) ) {
				$value = $value ? __( 'Yes', 'newsletter-optin-box' ) : __( 'No', 'newsletter-optin-box' );
			}

			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}

			if ( is_string( $value ) && ! empty( $field['options'] ) ) {
				$value = $field['options'][ $value ] ?? $value;
			}

			if ( is_array( $value ) ) {
				if ( ! empty( $field['options'] ) ) {
					$value = array_map(
						function ( $option ) use ( $field ) {
							return $field['options'][ $option ] ?? $option;
						},
						$value
					);
				}

				$value = implode( ', ', $value );
			}

			// Handle objects that have a __toString method
			if ( is_object( $value ) && method_exists( $value, '__toString' ) ) {
				$value = (string) $value;
			}

			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$data[] = array(
				'name'  => empty( $field['label'] ) ? $smart_tag : $field['label'],
				'value' => (string) $value,
			);
		}

		return array(
			'data' => array(
				array(
					'group_id'    => 'noptin',
					'group_label' => 'Noptin',
					'item_id'     => 'subscriber-' . $subscriber->get_id(),
					'data'        => $data,
				),
			),
			'done' => true,
		);
	}

	/**
	 * Registers the privacy eraser.
	 *
	 * @param array $erasers The registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['noptin'] = array(
			'eraser_friendly_name' => 'Noptin',
			'callback'             => array( __CLASS__, 'erase_subscriber_data' ),
		);

		return $erasers;
	}

	/**
	 * Erases subscriber data.
	 *
	 * @param string $email_address The email address to erase data for.
	 * @param int    $page WordPress erasure page. Batches always read from the start after deletion.
	 * @return array
	 */
	public static function erase_subscriber_data( $email_address, $page = 1 ) {
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		if ( ! is_string( $email_address ) || ! is_email( $email_address ) ) {
			return $result;
		}

		global $wpdb;
		try {
			// Delete bounded batches without offsets: earlier pages have already removed their rows.
			$logs = \Hizzle\Noptin\Emails\Logs\Main::query( array( 'email' => $email_address, 'per_page' => 100 ) );
			if ( is_wp_error( $logs ) || $wpdb->last_error ) {
				throw new \RuntimeException( __( 'Could not read newsletter activity. Try again.', 'newsletter-optin-box' ) );
			}
			foreach ( $logs as $log ) {
				$id = $log->get_id();
				$deleted = $log->delete( true );
				$exists = \Hizzle\Noptin\Emails\Logs\Main::query( array( 'id' => $id ), 'count' );
				if ( is_wp_error( $deleted ) || ! $deleted || is_wp_error( $exists ) || $wpdb->last_error || $exists ) {
					throw new \RuntimeException( is_wp_error( $deleted ) ? $deleted->get_error_message() : __( 'Could not delete newsletter activity. Try again.', 'newsletter-optin-box' ) );
				}
				$result['items_removed'] = true;
			}
			$remaining = \Hizzle\Noptin\Emails\Logs\Main::query( array( 'email' => $email_address ), 'count' );
			if ( is_wp_error( $remaining ) || $wpdb->last_error ) {
				throw new \RuntimeException( __( 'Could not read newsletter activity. Try again.', 'newsletter-optin-box' ) );
			}
			if ( $remaining ) {
				$result['done'] = false;
				return $result;
			}

			$subscriber = noptin_get_subscriber( $email_address );
			if ( $subscriber->exists() ) {
				$id = $subscriber->get_id();
				$deleted = $subscriber->delete( true );
				if ( is_wp_error( $deleted ) || ! $deleted || noptin_get_subscriber( $id )->exists() ) {
					throw new \RuntimeException( is_wp_error( $deleted ) ? $deleted->get_error_message() : __( 'Could not delete the newsletter subscription. Try again.', 'newsletter-optin-box' ) );
				}
				$result['items_removed'] = true;
				$result['messages'][] = __( 'Newsletter subscription deleted.', 'newsletter-optin-box' );
			}
		} catch ( \Throwable $error ) {
			$result['items_retained'] = true;
			$result['messages'][] = $error->getMessage();
		}
		return $result;
	}
}
