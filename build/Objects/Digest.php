<?php

namespace Hizzle\Noptin\Objects;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Collection digests.
 *
 * @since 3.0.0
 */
class Digest extends \Hizzle\Noptin\Emails\Types\Recurring {

	/**
	 * @var string The collection.
	 */
	public $collection;

	/**
	 * @var string The collection label.
	 */
	public $collection_label;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Collection $collection The collection.
	 * @return string
	 */
	public function __construct( $collection ) {
		parent::__construct();

		$this->collection_label           = $collection->label;
		$this->collection                 = $collection->type;
		$this->type                       = 'latest_' . $collection->plural_type() . '_digest';
		$this->notification_hook          = 'noptin_send_' . $this->type;
		$this->mail_config['integration'] = $collection->integration;
		$this->mail_config['digest']      = true;

		if ( 'post_type' === $collection->object_type ) {
			$this->mail_config['post_type'] = array(
				'name'  => $collection->type,
				'label' => $collection->label,
				'image' => $collection->icon,
			);
		}

		$this->add_hooks();
	}

	/**
	 * Retrieves the automated email type name.
	 *
	 */
	public function get_name() {
		return sprintf(
			// Translators: %s is the collection label.
			__( 'Latest %s', 'newsletter-optin-box' ),
			$this->collection_label
		);
	}

	/**
	 * Retrieves the automated email type description.
	 *
	 */
	public function get_description() {

		return sprintf(
			// Translators: %s is the collection label.
			__( 'Automatically send a daily, weekly, monthly or yearly email highlighting your latest %s.', 'newsletter-optin-box' ),
			strtolower( $this->collection_label )
		);
	}

	/**
	 * Returns the default subject.
	 *
	 */
	public function default_subject() {
		return sprintf(
			// Translators: %s is the collection label.
			__( 'Check out our latest %s', 'newsletter-optin-box' ),
			strtolower( $this->collection_label )
		);
	}

	/**
	 * Returns the default heading.
	 *
	 */
	public function default_heading() {
		return $this->default_subject();
	}

	/**
	 * Returns the default content.
	 *
	 */
	public function default_content_normal() {
		$collection = Store::get( $this->collection );

		if ( empty( $collection ) || 'post_type' !== $collection->object_type ) {
			return parent::default_content_normal();
		}

		return '<div>[[posts post_type="' . $collection->type . '" skiponempty=yes since_last_send=yes style=list]]</div>';
	}

	/**
	 * Prepares the default blocks.
	 *
	 * @return string
	 */
	protected function prepare_default_blocks() {
		$collection = Store::get( $this->collection );

		if ( empty( $collection ) ) {
			return '';
		}

		$name  = $collection->plural_type();
		$block = str_replace( '_', '-', $name );
		$query = self::query_string( self::get_block_query( $collection ) );
		ob_start();
		?>
<!-- wp:noptin/<?php echo esc_attr( $block ); ?> {"skipOnEmpty":true} -->
<div class="wp-block-noptin-<?php echo esc_attr( $block ); ?>">
[noptin_<?php echo esc_html( $name ); ?>_list query="<?php echo esc_html( $query ); ?>" columns=1 responsive=yes skiponempty=yes][/noptin_<?php echo esc_html( $name ); ?>_list]
</div>
<!-- /wp:noptin/<?php echo esc_attr( $block ); ?> -->
		<?php
		return ob_get_clean();
	}

	/** Resolve the registered digest rather than accepting a collection ID from a template. */
	public static function collection_for( $type, $subtype = '' ) {
		if ( $type instanceof \Hizzle\Noptin\Emails\Email ) {
			$subtype = $type->get_sub_type();
			$type    = $type->type;
		}
		// plural_type() appends one "s", even for types such as tribe_events.
		if ( 'automation' !== $type || ! is_string( $subtype ) || ! preg_match( '/^latest_(.+)s_digest$/D', $subtype, $matches ) ) {
			return null;
		}
		$collection = Store::get( $matches[1] );
		return $collection && $collection->can_list && $collection->is_stand_alone ? $collection : null;
	}

	/** Share the digest's query defaults between the built-in layout and imported designs. */
	public static function get_block_query( $collection ) {
		$query = array_merge(
			array(
				'number'  => 10,
				'order'   => 'desc',
				'orderby' => 'date',
			),
			$collection->query_defaults()
		);

		foreach ( $collection->get_filters() as $key => $data ) {
			if ( isset( $data['default'] ) && '' !== $data['default'] && array() !== $data['default'] ) {
				$query[ $key ] = $data['default'];
			}
		}

		return $query;
	}

	/** The editor stores booleans in block attributes but writes true/false in shortcode queries. */
	public static function query_string( $query ) {
		foreach ( $query as $key => $value ) {
			if ( is_bool( $value ) ) {
				$query[ $key ] = $value ? 'true' : 'false';
			}
		}
		return http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Returns the default frequency.
	 *
	 */
	public function default_frequency() {
		return 'monthly';
	}

	/**
	 * Registers the email sub types.
	 *
	 * @param array $types
	 * @return array
	 */
	public function register_automation_type( $types ) {
		$types = parent::register_automation_type( $types );

		$types[ $this->type ]['alt_category'] = $this->collection_label;
		if ( ! empty( $this->mail_config['integration'] ) ) {
			$types[ $this->type ]['subCategory'] = $this->collection_label;
			$types[ $this->type ]['keywords']    = array( $this->category );
		}
		return $types;
	}
}
