<?php

namespace Hizzle\Noptin\Subscribers;

defined( 'ABSPATH' ) || exit;

// Backwards compatibility.
define( 'NOPTIN_MANAGE_PREFERENCES_FILE', __FILE__ );

/**
 * Allows subscribers to manage their subscription preferences.
 *
 */
class Manage_Preferences {

	/**
	 * Error in current request.
	 */
	protected static $error_message;

	/**
	 * Success in current request.
	 */
	protected static $success_message;

	/**
	 * Subscriber updated during the current request.
	 *
	 * @var false|\Hizzle\Noptin\Subscribers\Subscriber
	 */
	protected static $updated_subscriber = false;

	/**
	 * Init variables.
	 *
	 * @since       1.0.0
	 */
	public static function init() {
		add_shortcode( 'noptin_manage_subscription', array( __CLASS__, 'get_form' ) );
		add_action( 'noptin_init', array( __CLASS__, 'maybe_add_update_subscriber' ), 100 );
	}

	/**
	 * Generates manage subscriptions HTML.
	 *
	 * @return string
	 */
	public static function get_form( $atts = array() ) {

		$atts = shortcode_atts(
			array(
				'subscribe_label' => __( 'Subscribe to our newsletter', 'newsletter-optin-box' ),
			),
			$atts,
			'noptin_manage_subscription'
		);

		// Generate mark-up.
		ob_start();
		self::display_form( $atts );
		return ob_get_clean();
	}

	/**
	 * Displays the manage subscriptions form.
	 *
	 * @return string
	 */
	public static function display_form( $atts = array() ) {

		if ( ! isset( $atts['subscribe_label'] ) ) {
			$atts['subscribe_label'] = __( 'Subscribe to our newsletter', 'newsletter-optin-box' );
		}

		// Prepare subscriber details.
		$subscriber = self::$updated_subscriber
			? self::$updated_subscriber
			: noptin_get_subscriber( get_current_noptin_subscriber_id() );
		$defaults   = array();

		if ( get_current_user_id() && ! $subscriber->exists() ) {
			$user = get_userdata( get_current_user_id() );

			if ( ! $subscriber->exists() ) {
				$subscriber = noptin_get_subscriber( $user->user_email );
			}

			$defaults = array(
				'email'      => $user->user_email,
				'first_name' => $user->first_name,
				'last_name'  => $user->last_name,
				'name'       => $user->display_name,
			);
		}

		if ( ! $subscriber->exists() ) {
			$subscriber = false;
		}

		$subscribed        = $subscriber && 'subscribed' === $subscriber->get_status();
		$can_change_status = ! $subscriber || in_array( $subscriber->get_status(), array( 'subscribed', 'unsubscribed' ), true );

		?>
			<style>
				.noptin-manage-subscriptions p,
				.noptin-field-wrapper {
					padding: 0.1875em;
					margin: 0 0 0.375em;
				}

				.noptin-actions-page-inner .noptin-manage-subscriptions p {
					padding: 0;
					margin: 0 0 16px;
				}

				.noptin-manage-subscriptions .noptin-label {
					font-weight: 700;
					display: block;
				}

				.noptin-manage-subscriptions .noptin-text {
					margin: 0;
					min-height: 32px;
					width: 100%;
					max-width: 610px;
					display: block;
					box-sizing: border-box;
					height: auto;
					padding: 12px;
				}

				.noptin-manage-subscription-success-div p {
					color: green;
				}

				.noptin-manage-subscription-error-div p {
					color: red;
				}

				.noptin-actions-page-inner .button {
					box-sizing: border-box;
					padding: 12px;
				}

				.screen-reader-text {
					border: 0;
					clip: rect(1px,1px,1px,1px);
					-webkit-clip-path: inset(50%);
					clip-path: inset(50%);
					height: 1px;
					margin: -1px;
					overflow: hidden;
					padding: 0;
					position: absolute;
					width: 1px;
					word-wrap: normal!important;
				}
			</style>
			<form class="noptin-manage-subscriptions" method="POST" action="<?php echo esc_url_raw( add_query_arg( array() ) ); ?>">

				<?php if ( ! empty( self::$error_message ) ) : ?>
					<div class="noptin-manage-subscription-error-div">
						<p><?php echo esc_html( self::$error_message ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( self::$success_message ) ) : ?>
					<div class="noptin-manage-subscription-success-div">
						<p><?php echo esc_html( self::$success_message ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( $can_change_status && apply_filters( 'noptin_manage_subscriptions_show_status_field', true ) && ! empty( $atts['subscribe_label'] ) ) : ?>
					<input type="hidden" name="noptin_fields[status]" value="unsubscribed" />
					<label class="noptin-field-wrapper noptin-field-wrapper--status" style="display: block;">
						<input type="checkbox" name="noptin_fields[status]" value="subscribed" <?php checked( $subscribed ); ?> />
						<span>
							<?php echo esc_html( $atts['subscribe_label'] ); ?>
						</span>
					</label>
				<?php endif; ?>

				<?php

				foreach ( get_noptin_custom_fields( true ) as $custom_field ) {

					if ( 'status' === $custom_field['merge_tag'] ) {
						continue;
					}

					if ( ! empty( $custom_field['dynamic'] ) ) {
						continue;
					}

					if ( ! empty( $defaults[ $custom_field['merge_tag'] ] ) ) {
						printf(
							'<input type="hidden" name="noptin_fields[%s]" value="%s" />',
							esc_attr( $custom_field['merge_tag'] ),
							esc_attr( $defaults[ $custom_field['merge_tag'] ] )
						);

						continue;
					}

					// Display the field.
					$custom_field['wrap_name'] = true;
					$custom_field['show_id']   = true;

					if ( $subscriber ) {
						$custom_field['value'] = $subscriber->get( $custom_field['merge_tag'] );
					}

					echo '<div class="noptin-field-wrapper noptin-field-wrapper--' . esc_attr( $custom_field['merge_tag'] ) . '">';
					display_noptin_custom_field_input( $custom_field );
					echo '</div>';
				}

					wp_nonce_field( 'noptin-manage-subscription-nonce', 'noptin-manage-subscription-nonce' );
				?>

				<input type="hidden" name="noptin-subscriber-key" value="<?php echo $subscriber ? esc_attr( $subscriber->get_confirm_key() ) : ''; ?>" />

				<div class="noptin-field-wrapper noptin-field-wrapper--submit">
					<input type="submit" name="submit" class="btn button wp-element-button" value="<?php esc_attr_e( 'Update Preferences', 'newsletter-optin-box' ); ?>" />
				</div>
			</form>
		<?php
	}

	/**
	 * Adds / Updates a subscriber when they submit the update preferences form.
	 *
	 * @return string
	 */
	public static function maybe_add_update_subscriber() {

		// Abort if no submission was made.
		if ( empty( $_POST['noptin-manage-subscription-nonce'] ) || empty( $_POST['noptin_fields'] ) ) {
			return;
		}

		// Verify nonce.
		if ( ! is_string( $_POST['noptin-manage-subscription-nonce'] ) || ! wp_verify_nonce( $_POST['noptin-manage-subscription-nonce'], 'noptin-manage-subscription-nonce' ) ) {
			self::$error_message = __( 'Could not verify nonce. Please try again.', 'newsletter-optin-box' );
			return;
		}

		// Malformed public payloads must not reach WordPress's string-only email validation.
		$posted = is_array( $_POST['noptin_fields'] ) ? wp_unslash( $_POST['noptin_fields'] ) : array();
		if ( empty( $posted['email'] ) || ! is_string( $posted['email'] ) || ! is_email( $posted['email'] ) ) {
			self::$error_message = __( 'Missing or invalid email address.', 'newsletter-optin-box' );
			return;
		}

		$posted['email'] = sanitize_email( $posted['email'] );

		$prepared = array( 'email' => $posted['email'] );

		foreach ( get_noptin_custom_fields( true ) as $custom_field ) {
			if ( 'status' === $custom_field['merge_tag'] ) {
				continue;
			}

			if ( isset( $posted[ $custom_field['merge_tag'] ] ) ) {
				$prepared[ $custom_field['merge_tag'] ] = $posted[ $custom_field['merge_tag'] ];
			} elseif ( empty( $custom_field['dynamic'] ) && 'multi_checkbox' === $custom_field['type'] ) {
				// Browsers omit multi-checkbox fields when all options are unchecked.
				$prepared[ $custom_field['merge_tag'] ] = array();
			}
		}

		$subscriber = false;

		// Retrieve subscriber by key.
		if ( ! empty( $_POST['noptin-subscriber-key'] ) ) {
			$subscriber_key = sanitize_text_field( wp_unslash( $_POST['noptin-subscriber-key'] ) );
			$subscriber     = noptin_get_subscriber( $subscriber_key );

			if (
				! $subscriber->exists() ||
				! hash_equals( (string) $subscriber->get( 'confirm_key' ), $subscriber_key )
			) {
				$subscriber = false;
			}
		}

		// Start a separate subscription for a new address. Keep the original
		// record tied to the address that received its preferences key.
		$changing_email = $subscriber && strcasecmp( $subscriber->get_email(), $prepared['email'] ) !== 0;
		if ( $changing_email ) {
			$subscriber = false;
		}

		// Do not update existing subscribers unless the request has a valid subscriber key,
		// or the logged-in user owns the subscriber email.
		if ( empty( $subscriber ) ) {
			$existing       = noptin_get_subscriber( $prepared['email'] );
			$prepared_email = strtolower( $prepared['email'] );
			$existing_email = strtolower( (string) $existing->get( 'email' ) );

			if ( $existing->exists() && $existing_email === $prepared_email ) {
				$user       = wp_get_current_user();
				$user_email = strtolower( sanitize_email( $user->user_email ) );

				if ( ! empty( $user_email ) && $user_email === $prepared_email ) {
					$subscriber = $existing;
				} else {
					self::$error_message = 'Please try again with a different email address.';
					return;
				}
			}
		}

		// The status checkbox only controls new subscriptions and subscribers
		// whose current status is subscribed or unsubscribed. Ignore forged values.
		if (
			isset( $posted['status'] ) &&
			in_array( $posted['status'], array( 'subscribed', 'unsubscribed' ), true ) &&
			( ! $subscriber || in_array( $subscriber->get_status(), array( 'subscribed', 'unsubscribed' ), true ) )
		) {
			$prepared['status'] = $posted['status'];
		}

		$double_optin_enabled = noptin_has_enabled_double_optin() || (bool) get_noptin_option( 'double_optin', false );
		if ( $double_optin_enabled && ! $subscriber && isset( $prepared['status'] ) && 'subscribed' === $prepared['status'] ) {
			// A new address must confirm its subscription. Existing unsubscribed
			// records can be resubscribed by their key or their logged-in owner.
			$prepared['status'] = 'pending';
		}

		// Create or update subscriber.
		if ( empty( $subscriber ) ) {
			$result = add_noptin_subscriber(
				array_merge(
					array(
						'source' => 'Manage Preferences',
					),
					$prepared
				)
			);
		} else {
			$result = update_noptin_subscriber( $subscriber, $prepared );
		}

		if ( is_string( $result ) ) {
			self::$error_message = $result;
		} elseif ( is_wp_error( $result ) ) {
			self::$error_message = $result->get_error_message();
		} else {
			$saved_subscriber = noptin_get_subscriber( $result );

			if ( $saved_subscriber->exists() ) {
				/**
				 * Fires after a successful Manage Preferences form submission, even if no values changed.
				 *
				 * @param Subscriber $saved_subscriber The subscriber record saved by the form.
				 */
				do_action( 'noptin_subscriber_preferences_saved', $saved_subscriber );
			}

			if ( ! $double_optin_enabled || $saved_subscriber->get_confirmed() ) {
				self::$updated_subscriber = $saved_subscriber;
			}

			if ( $changing_email ) {
				self::$success_message = 'pending' === $saved_subscriber->get_status()
					? __( 'The new address is pending email confirmation. Your original subscription is unchanged.', 'newsletter-optin-box' )
					: __( 'Your preferences for the new address were saved. Your original subscription is unchanged.', 'newsletter-optin-box' );
			} elseif ( 'pending' === $saved_subscriber->get_status() ) {
				self::$success_message = __( 'Your subscription is pending email confirmation.', 'newsletter-optin-box' );
			} else {
				self::$success_message = __( 'Your changes have been saved', 'newsletter-optin-box' );
			}
		}
	}
}
