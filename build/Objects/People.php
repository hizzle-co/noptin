<?php

/**
 * Container for a collection of people.
 *
 * @since   1.0.0
 */

namespace Hizzle\Noptin\Objects;

defined( 'ABSPATH' ) || exit;

/**
 * Container for a collection of people.
 */
abstract class People extends Collection {

	/**
	 * @var string object type.
	 */
	public $object_type = 'person';

	/**
	 * @var string The email sender for this collection.
	 */
	public $email_sender;

	/**
	 * @var string The email sender options for this collection.
	 */
	public $email_sender_options;

	/**
	 * Class constructor.
	 */
	public function __construct() {
		do_action( 'noptin_init_people_collection_object', $this );

		if ( ! empty( $this->email_sender ) ) {
			add_filter( 'noptin_' . $this->email_sender . '_email_sender_collection_object', array( $this, 'get_instance' ) );
			add_action( 'noptin_init_current_email_recipient', array( $this, 'prepare_email_test_sender_data' ) );

			if ( ! empty( $this->email_sender_options ) ) {
				add_filter( 'noptin_bulk_email_senders', array( $this, 'add_email_sender' ), 5 );
			}
		}

		$this->title_field = 'email';
		$this->image_field = 'avatar_url';

		add_action( 'noptin_init_current_email_recipient', array( $this, 'maybe_set_current_noptin_email' ), 5 );
		parent::__construct();
	}

	/**
	 * Retrieves a single person from a WordPress user.
	 *
	 * @param \WP_User $user The user.
	 * @return Person $person The person.
	 */
	public function get_from_user( $user ) {
		return $this->get_from_email( $user->user_email );
	}

	/**
	 * Retrieves a single person from an email address.
	 *
	 * @param string $email The email address.
	 * @return Person $person The person.
	 */
	abstract public function get_from_email( $email );

	/**
	 * Retrieves fields that can be calculated from an email address.
	 */
	public function provides() {
		return array();
	}

	/**
	 * Adds provided fields.
	 *
	 * @since 3.0.0
	 * @return array
	 */
	protected function add_provided( $fields ) {
		foreach ( $this->get_related_collections() as $collection ) {

			/** @var People $collection */
			$provides = $collection->provides();

			if ( empty( $provides ) || $this->integration === $collection->integration ) {
				continue;
			}

			foreach ( $provides as $key => $field ) {
				if ( is_array( $field ) ) {
					$fields[ "{$collection->type}.{$key}" ] = array_merge(
						$field,
						array(
							'label' => $collection->singular_label . ' >> ' . $field['label'],
						)
					);
				}
			}
		}

		return $fields;
	}

	/**
	 * (Maybe) Registers the object.
	 */
	public function register_object( $objects ) {
		$objects = parent::register_object( $objects );

		if ( ! empty( $this->email_sender ) && isset( $objects[ $this->type ] ) ) {
			$objects[ $this->type ]['sender'] = $this->email_sender;
		}

		return $objects;
	}

	/**
	 * Prepares test data.
	 *
	 * @param \Hizzle\Noptin\Emails\Email $email
	 */
	public function prepare_email_test_sender_data( $email ) {
		$recipient = \Hizzle\Noptin\Emails\Main::$current_email_recipient;

		// Abort if not test mode.
		if ( ! $email || ! $email->is_mass_mail() || $email->get_sender() !== $this->email_sender || ! empty( $recipient[ $this->type ] ) || ! isset( $recipient['mode'] ) || 'preview' !== $recipient['mode'] ) {
			return;
		}

		$person = $this->prepare_test_record( $recipient['email'] ?? '', $email->get_manual_recipients_ids() );
		if ( $person && $person->exists() ) {
			\Hizzle\Noptin\Emails\Main::$current_email_recipient[ $this->type ] = $person->get( 'id' );
		}
	}

	/**
	 * Resolve a test subject independently of delivery eligibility or subscription status.
	 *
	 * Matching addresses always win over selected samples and the legacy sample picker.
	 * Future automation tests can use this same result without sending or mutating records.
	 *
	 * @param string $email Address whose data is requested.
	 * @param array $preferred_ids Optional sample IDs, in preference order.
	 * @return array{record: ?Person, is_sample: bool}
	 */
	public function resolve_test_record( $email, $preferred_ids = array() ) {
		if ( is_string( $email ) && is_email( $email ) ) {
			$person = $this->get_from_email( $email );
			if ( $person && $person->exists() ) {
				return array(
					'record'    => $person,
					'is_sample' => false,
				);
			}
		}

		// Resolve the legacy arbitrary sample only if no selected sample exists.
		$preferred_ids[] = null;
		foreach ( $preferred_ids as $id ) {
			$id = null === $id ? $this->get_test_id() : $id;
			if ( empty( $id ) ) {
				continue;
			}
			$person = $this->get( $id );
			if ( $person && $person->exists() ) {
				return array(
					'record'    => $person,
					'is_sample' => true,
				);
			}
		}

		return array(
			'record'    => null,
			'is_sample' => true,
		);
	}

	/**
	 * Prepare shared preview/test data and record any sample substitution for the UI.
	 *
	 * @param string $email Requested address.
	 * @param array $preferred_ids Optional sample IDs.
	 * @return ?Person Resolved record, or null when the collection has no sample.
	 */
	public function prepare_test_record( $email, $preferred_ids = array() ) {
		$recipient =& \Hizzle\Noptin\Emails\Main::$current_email_recipient;
		if ( ! empty( $recipient[ $this->type ] ) ) {
			array_unshift( $preferred_ids, $recipient[ $this->type ] );
		}
		$result = $this->resolve_test_record( $email, $preferred_ids );
		$person = $result['record'];
		unset( $recipient['test_data_notices'][ $this->type ] );
		if ( $result['is_sample'] ) {
			$recipient['test_data_notices'][ $this->type ] = $person
				? sprintf(
					'No matching record was found in %1$s. Using sample data from %2$s (ID %3$s). Personalized links refer to this sample record.',
					$this->label,
					$person->get_email(),
					$person->get( 'id' )
				)
				: sprintf(
					'No matching or sample record is available in %s. Its merge tags will use their fallback values.',
					$this->label
				);
		}
		return $person;
	}

	/**
	 * Build person-trigger test inputs using the same resolver as email previews.
	 *
	 * @param \Hizzle\Noptin\Automation_Rules\Automation_Rule $rule Rule being previewed.
	 * @return array
	 * @throws \Exception When no real or sample person is available.
	 */
	public function get_test_args( $rule ) {
		$recipient = \Hizzle\Noptin\Emails\Main::$current_email_recipient;
		$email     = 'preview' === ( $recipient['mode'] ?? '' )
			? ( $recipient['email'] ?? '' )
			: wp_get_current_user()->user_email;

		$person    = $this->prepare_test_record( $email );
		if ( ! $person ) {
			throw new \Exception( 'No test ' . esc_html( $this->singular_label ) . ' found.' );
		}

		\Hizzle\Noptin\Emails\Main::$current_email_recipient[ $this->type ] = $person->get( 'id' );

		return array(
			'object_id'  => $person->get( 'id' ),
			'subject_id' => $person->get( 'id' ),
		);
	}

	/**
	 * Retrieves a test ID.
	 *
	 */
	abstract public function get_test_id();

	/**
	 * Retrieves email sender settings.
	 *
	 * @return array
	 */
	public function get_sender_settings() {
		return array();
	}

	/**
	 * Retrieves email recipients.
	 *
	 * @param \Hizzle\Noptin\Emails\Email $email
	 */
	public function get_newsletter_recipients( $options, $email ) {
		return array();
	}

	/**
	 * Retrieves batched email recipients.
	 *
	 * @param \Hizzle\Noptin\Emails\Email $email
	 */
	public function get_batched_newsletter_recipients( $options, $campaign, $batch_size, $offset ) {
		// If we're here, then the collection doesn't support batching.
		return $this->get_newsletter_recipients( $options, $campaign );
	}

	/**
	 * Adds email sender to the list of available email senders.
	 *
	 * @param array $senders
	 * @return array
	 */
	public function add_email_sender( $senders ) {
		$senders[ $this->email_sender ] = new People_List( $this );

		return $senders;
	}

	/**
	 * (Maybe) Sets the current Noptin email.
	 */
	public function maybe_set_current_noptin_email() {
		// Backwards compatibility for users and subscribers.
		$old_keys = array(
			'user'       => 'uid',
			'subscriber' => 'sid',
		);

		foreach ( $old_keys as $type => $key ) {
			if ( $type === $this->type && empty( \Hizzle\Noptin\Emails\Main::$current_email_recipient[ $type ] ) && ! empty( \Hizzle\Noptin\Emails\Main::$current_email_recipient[ $key ] ) ) {
				\Hizzle\Noptin\Emails\Main::$current_email_recipient[ $type ] = \Hizzle\Noptin\Emails\Main::$current_email_recipient[ $key ];
				unset( \Hizzle\Noptin\Emails\Main::$current_email_recipient[ $key ] );
			}
		}

		if ( ! empty( \Hizzle\Noptin\Emails\Main::$current_email_recipient['email'] ) && is_email( \Hizzle\Noptin\Emails\Main::$current_email_recipient['email'] ) ) {
			return;
		}

		if ( ! empty( \Hizzle\Noptin\Emails\Main::$current_email_recipient[ $this->type ] ) ) {
			$record = $this->get( \Hizzle\Noptin\Emails\Main::$current_email_recipient[ $this->type ] );

			if ( ! $record ) {
				return;
			}

			$email = $record->get( 'email' );

			if ( is_string( $email ) && is_email( $email ) ) {
				$GLOBALS['current_noptin_email']                              = $email;
				\Hizzle\Noptin\Emails\Main::$current_email_recipient['email'] = $email;
			}
		}
	}
}
