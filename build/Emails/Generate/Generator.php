<?php
/**
 * Emails API: Generator.
 *
 * Generates an email's content.
 *
 * @since   1.7.0
 * @package Noptin
 */

namespace Hizzle\Noptin\Emails\Generate;

use Hizzle\Noptin\Emails\Email;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Generates an email's content.
 *
 * @since 1.7.0
 * @internal
 * @ignore
 */
class Generator {

	/**
	 * Which type of image to generate.
	 *
	 * Example, normal, plain_text, raw_html.
	 *
	 * @see get_noptin_email_types()
	 * @var string
	 */
	public $type = 'normal';

	/**
	 * The unprocessed email content.
	 *
	 * @var string
	 */
	public $content = '';

	/**
	 * The template to use.
	 *
	 * @see get_classic_noptin_email_templates()
	 * @var string
	 */
	public $template = 'paste';

	/**
	 * The heading text to pass onto the template.
	 *
	 * @var string
	 */
	public $heading = '';

	/**
	 * The footer text to pass onto the template.
	 *
	 * @var string
	 */
	public $footer_text = '';

	/**
	 * The preview text to pass onto the template.
	 *
	 * @var string
	 */
	public $preview_text = '';

	/**
	 * The recipient for this email.
	 *
	 * @var array
	 */
	public $recipient = array();

	/**
	 * The campaign for this email.
	 *
	 * @var int|false
	 */
	public $campaign_id = false;

	/**
	 * The campaign for this email.
	 *
	 * @var Email
	 */
	public $campaign;

	/**
	 * Whether or not to track the email.
	 *
	 * @var bool
	 */
	public $track = true;

	/**
	 * Class constructor.
	 *
	 * @param array $args
	 */
	public function __construct( $args = array() ) {

		// Prefill class variables.
		foreach ( $args as $key => $value ) {
			$this->$key = $value;
		}
	}

	/**
	 * Generates the email's content.
	 *
	 * @param array $args
	 * @return string|\WP_Error
	 */
	public function generate( $args = array() ) {

		// Prefill class variables.
		foreach ( $args as $key => $value ) {
			$this->$key = $value;
		}

		// Ensure we have an email type.
		if ( empty( $this->type ) ) {
			$this->type = 'normal';
		}

		// Ensure we have content.
		if ( empty( $this->content ) ) {
			return new \WP_Error( 'missing_content', __( 'The email body cannot be empty.', 'newsletter-optin-box' ) );
		}

		$method = array( $this, "generate_{$this->type}_email" );
		$email  = $this->content;

		if ( is_callable( $method ) ) {
			$email = call_user_func( $method );
		}

		return apply_filters( 'generate_noptin_email', $email, $this );
	}

	/**
	 * Generates a plain text email.
	 *
	 * @return string
	 */
	public function generate_plain_text_email() {

		// Prepare content.
		$content = trim( $this->content );

		// Maybe add an unsubscribe url.
		$add_unsubscribe_url = apply_filters( 'noptin_add_unsubscribe_url_to_plain_text_email', true, $this );
		if ( false === stripos( $content, '[[unsubscribe_url]]' ) && true === $add_unsubscribe_url ) {
			$content .= "\n\n[" . __( 'Unsubscribe', 'newsletter-optin-box' ) . ']([[unsubscribe_url]])';
		}

		// Render merge tags.
		$content = noptin_parse_email_content_tags( $content );

		// Ensure that shortcodes are not wrapped in paragraphs.
		$content = shortcode_unautop( $content );

		// Render item lists while the email-only shortcode flag is active.
		$content = self::handle_item_lists_shortcode( $content );

		// Execute shortcodes.
		$content = self::render_shortcodes( $content );

		// Remove embeds before the HTML-to-text parser can absorb their siblings.
		$content = $this->remove_script_tags( $content );

		// Balance tags.
		$content = force_balance_tags( $content );

		// Remove double http://.
		$content = $this->fix_links_with_double_http( $content );

		// Strip HTML.
		$content = noptin_convert_html_to_text( $content );

		// Filters a post processed email.
		return apply_filters( 'noptin_generate_plain_text_email_content', $content, $this );
	}

	/**
	 * Generates a raw HTML email.
	 *
	 * @return string
	 */
	public function generate_raw_html_email() {
		$this->preview_text = '';
		return $this->post_process( trim( $this->content ) );
	}

	/**
	 * Generates a template-based email.
	 *
	 * @return string
	 */
	public function generate_normal_email() {

		// Prepare vars.
		$content  = $this->content;
		$template = $this->template;
		$email    = $content;

		// Ensure the chosen template is supported.
		if ( ! array_key_exists( $template, get_classic_noptin_email_templates() ) ) {
			$template       = 'none';
			$this->template = 'none';
		}

		$settings = get_noptin_email_template_settings( $template, $this->campaign );

		// Check if the template exists.
		$is_local_template = locate_noptin_template( "email-templates/$template/email-body.php" );

		// ... then process local template.
		if ( ! empty( $is_local_template ) ) {
			ob_start();

			// Heading.
			get_noptin_template(
				"email-templates/$template/email-header.php",
				array(
					'email_heading' => $this->heading,
					'settings'      => $settings,
				)
			);

			// Body.
			get_noptin_template(
				"email-templates/$template/email-body.php",
				array(
					'content'  => $content,
					'settings' => $settings,
				)
			);

			// Footer.
			get_noptin_template(
				"email-templates/$template/email-footer.php",
				array(
					'footer'   => wpautop( $this->footer_text ),
					'settings' => $settings,
				)
			);

			$email = ob_get_clean();
		}

		// Allow other plugins to filter generated email content.
		$email = apply_filters( 'noptin_email_after_apply_template', $email, $this );

		// Post-process and return.
		return $this->post_process( $email );
	}

	/**
	 * Generates a visual email.
	 *
	 * @return string
	 */
	public function generate_visual_email() {

		if ( ! empty( $this->campaign_id ) ) {
			$GLOBALS['post'] = get_post( $this->campaign_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			setup_postdata( $GLOBALS['post'] );
		}

		// Prepare vars.
		$content  = do_blocks( $this->content );
		$template = 'noptin-visual';
		$email    = $content;

		$settings = get_noptin_email_template_settings( $template, $this->campaign );

		// Check if the template exists.
		$is_local_template = locate_noptin_template( "email-templates/$template/email-body.php" );

		// ... then process local template.
		if ( ! empty( $is_local_template ) ) {
			ob_start();

			// Heading.
			get_noptin_template(
				"email-templates/$template/email-header.php",
				array(
					'email_heading' => $this->campaign->get_subject(),
					'settings'      => $settings,
				)
			);

			// Body.
			get_noptin_template(
				"email-templates/$template/email-body.php",
				array(
					'content'  => $content,
					'settings' => $settings,
				)
			);

			// Footer.
			get_noptin_template(
				"email-templates/$template/email-footer.php",
				array(
					'settings' => $settings,
				)
			);

			$email = ob_get_clean();
		}

		wp_reset_postdata();

		// Post-process and return.
		return $this->post_process( $email );
	}

	/**
	 * Post processes the email content.
	 *
	 * @param string $content
	 * @return string
	 */
	public function post_process( $content ) {

		if ( empty( $content ) ) {
			return $content;
		}

		// Explicit priorities preserve hook positions while allowing processors between steps.
		$processors = array(

			// Inject preheader.
			10  => array( $this, 'inject_preheader' ),

			// Ensure that shortcodes are not wrapped in paragraphs.
			20  => 'shortcode_unautop',

			// Process list items.
			30  => __CLASS__ . '::handle_item_lists_shortcode',

			// Do merge tags.
			40  => 'noptin_parse_email_content_tags',

			// Execute shortcodes.
			50  => __CLASS__ . '::render_shortcodes',

			// Remove scripts and unsupported embeds before any DOM parsing.
			55  => array( $this, 'remove_script_tags' ),

			// Add class to clickable links.
			70  => array( $this, 'add_class_to_clickable_links' ),

			// Track opens.
			80  => array( $this, 'inject_tracking_pixel' ),

			// Balance tags.
			90  => 'force_balance_tags',

			// Remove double http://.
			100 => array( $this, 'fix_links_with_double_http' ),

			// Backup hrefs.
			110 => array( $this, 'backup_hrefs' ),

			// Inline CSS styles.
			120 => array( $this, 'inline_styles' ),

			// Remove unused classes and ids.
			140 => array( $this, 'clean_html' ),

			// Clean <style> tags.
			150 => array( $this, 'clean_style_tags' ),

			// Restore hrefs.
			160 => array( $this, 'restore_hrefs' ),

			// Add UTM parameters.
			170 => array( $this, 'add_utm_parameters' ),

			// Make links trackable.
			180 => array( $this, 'make_links_trackable' ),
		);

		foreach ( $processors as $priority => $processor ) {
			add_filter(
				'noptin_post_process_email_content',
				$processor,
				$priority
			);
		}

		// Apply all filters.
		$content = apply_filters( 'noptin_post_process_email_content', $content, $this );

		foreach ( $processors as $priority => $processor ) {
			remove_filter(
				'noptin_post_process_email_content',
				$processor,
				$priority
			);
		}

		return $content;
	}

	/**
	 * Render email shortcodes without executing podcast players.
	 *
	 * @param string $content Email or post content being included in an email.
	 * @return string
	 */
	public static function render_shortcodes( $content ) {
		$content = preg_replace_callback(
			'/' . get_shortcode_regex( array( 'powerpress' ) ) . '/s',
			static function () {
				return '';
			},
			$content
		);
		return do_shortcode( $content );
	}

	/**
	 * Processing step: Remove scripts and unsupported email embeds.
	 *
	 * @param string $content
	 * @return string
	 */
	public function remove_script_tags( $content ) {
		return preg_replace( '/<(script|svg|iframe|meta|object|embed|applet|link)[^>]*?>.*?<\/\1>/is', '', $content );
	}

	/**
	 * Expand item lists while retaining literal protection for subsequent email parsing.
	 *
	 * @param string $content Email template.
	 * @return string Intermediate email markup.
	 */
	public static function handle_item_lists_shortcode( $content ) {
		global $shortcode_tags;

		if ( empty( $content ) ) {
			return $content;
		}

		// Save original shortcodes.
		$original_shortcodes = $shortcode_tags;

		// Remove all shortcodes.
		$shortcode_tags = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		// Process shortcodes that begin with noptin_ and end with _list.
		foreach ( $original_shortcodes as $shortcode => $callback ) {
			if ( strpos( $shortcode, 'noptin_' ) === 0 && strpos( $shortcode, '_list' ) !== false ) {
				$shortcode_tags[ $shortcode ] = $callback; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}

		// A distinct callback keeps nested list rendering from clearing the outer flag.
		$allow_item_lists = static function () {
			return true;
		};
		add_filter( 'noptin_render_email_item_lists', $allow_item_lists );

		try {
			$content = do_shortcode( $content );
		} finally {
			remove_filter( 'noptin_render_email_item_lists', $allow_item_lists );

			// Restore original shortcodes
			$shortcode_tags = $original_shortcodes; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		return $content;
	}

	public static function get_charset() {
		$charset = get_bloginfo( 'charset' );

		if ( empty( $charset ) ) {
			$charset = 'UTF-8';
		}

		return $charset;
	}

	/**
	 * Loads the HTML into a DOMDocument object.
	 *
	 * @param string $html The HTML content to load.
	 * @return \DOMDocument The loaded DOMDocument object.
	 */
	public static function load_html_document( $html ) {
		$charset = self::get_charset();
		$doc     = new \DOMDocument( '1.0', $charset );

		if ( function_exists( 'mb_encode_numericentity' ) ) {
			$html = mb_encode_numericentity( $html, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), $charset );
		}

		$flags = 0;

		if ( defined( 'LIBXML_HTML_NOIMPLIED' ) ) {
			$flags |= LIBXML_HTML_NOIMPLIED;
		}

		if ( defined( 'LIBXML_HTML_NODEFDTD' ) ) {
			$flags |= LIBXML_HTML_NODEFDTD;
		}

		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( $html, $flags );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$doc->formatOutput = true;

		return $doc;
	}

	public function clean_html( $html ) {

		// Check if DOMDocument is available.
		if ( ! class_exists( 'DOMDocument' ) || empty( $html ) ) {
			return $html;
		}

		// Parse the CSS.
		preg_match_all( '/\.([a-z0-9_-]+)/i', $html, $classes );
		preg_match_all( '/#([a-z0-9_-]+)/i', $html, $ids );

		// Convert the arrays to associative arrays for faster lookup.
		$remove_classes = array( 'noptin-block__margin-wrapper' );
		$all_classes    = array_diff_key( array_flip( $classes[1] ), array_flip( $remove_classes ) );
		$ids            = array_flip( $ids[1] );

		// Load the HTML.
		$doc = $this->load_html_document( $html );

		// Iterate over all elements.
		$xpath    = new \DOMXPath( $doc );
		$elements = $xpath->query( '//*' );

		if ( empty( $elements ) ) {
			return $html;
		}

		foreach ( $elements as $element ) {
			/** @var \DOMElement $element */

			// Snapshot attributes so removing one cannot skip the next attribute.
			foreach ( iterator_to_array( $element->attributes ?? array() ) as $attribute ) {
				$attr_name  = strtolower( $attribute->name );
				$attr_value = $attribute->value;

				if ( empty( $attr_value ) ) {
					continue;
				}

				// Sanitize style attribute.
				if ( 'style' === $attr_name ) {
					$element->setAttribute( 'style', $this->sanitize_inline_css( $attr_value ) );
					continue;
				}

				// Remove event handlers like onclick, onerror, etc.
				if ( 0 === strpos( $attr_name, 'on' ) ) {
					$element->removeAttribute( $attribute->name );
					continue;
				}

				// Sanitize href and src attributes: allow only http, https, mailto, tel
				if ( in_array( $attr_name, array( 'href', 'src' ), true ) ) {
					$element->setAttribute( $attribute->name, sanitize_url( $attr_value ) );
					continue;
				}

				$attribute->value = esc_attr( $attr_value );
			}

			// If element has data-remove attribute, remove closest parent element that has the same selector.
			if ( $element->hasAttribute( 'data-remove' ) ) {
				$selector = $element->getAttribute( 'data-remove' );
				$parent   = $element->parentNode;
				/** @var \DOMElement $parent */
				while ( $parent && ! ( $parent->nodeName === $selector || ( $parent->hasAttribute( 'class' ) && strpos( $parent->getAttribute( 'class' ), $selector ) !== false ) || ( $parent->hasAttribute( 'id' ) && $parent->getAttribute( 'id' ) === $selector ) ) ) {
					/** @var \DOMElement $parent */
					$parent = $parent->parentNode;
				}
				if ( $parent ) {
					$parent->parentNode->removeChild( $parent );
				}
			}

			$is_block_element = in_array( $element->nodeName, array( 'div', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li' ), true );

			// Remove empty paragraphs or those with only whitespace.
			if ( $is_block_element && $element->hasChildNodes() ) {
				$has_content = false;

				foreach ( $element->childNodes as $child ) {
					// Check if the child is an element or if the <p> tag contains non-whitespace text
					if ( XML_ELEMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && trim( $child->nodeValue ) !== '' ) ) {
						$has_content = true;
						break;
					}
				}

				// If <p> tag only contains whitespace, remove it
				if ( ! $has_content ) {
					$element->parentNode->removeChild( $element );
					continue;
				}
			} elseif ( $is_block_element && ! $element->hasChildNodes() ) {
				// If <p> tag has no children, remove it
				$element->parentNode->removeChild( $element );
				continue;
			}

			// If you have issues with background colors on <td> or <table> tags,
			// then it is possible that the fallback color hasn’t been added correctly in style or bgcolor
			if ( 'td' === $element->nodeName || 'table' === $element->nodeName ) {
				if ( $element->hasAttribute( 'style' ) ) {
					$style = $element->getAttribute( 'style' );

					if ( preg_match( '/background-color:([^;]+);/', $style, $matches ) && ! $element->hasAttribute( 'bgcolor' ) ) {
						$bgcolor = $matches[1];

						if ( ! empty( $bgcolor ) ) {
							$element->setAttribute( 'bgcolor', trim( $bgcolor ) );
						}
					}
				}
			}

			if ( 'table' === $element->nodeName && $element->hasAttribute( 'class' ) ) {

				// Remove tables with .noptin-button-block__wrapper that have a child a element with an empty or missing href attribute.
				if ( false !== strpos( $element->getAttribute( 'class' ), 'noptin-button-block__wrapper' ) ) {
					$anchors = $element->getElementsByTagName( 'a' );

					if ( empty( $anchors->length ) ) {
						$element->parentNode->removeChild( $element );
						continue;
					}

					$missing_href      = ! $anchors->item( 0 )->hasAttribute( 'href' ) || empty( $anchors->item( 0 )->getAttribute( 'href' ) );
					$missing_data_href = ! $anchors->item( 0 )->hasAttribute( 'data-href' ) || empty( $anchors->item( 0 )->getAttribute( 'data-href' ) );
					$has_either        = ! $missing_href || ! $missing_data_href;
					if ( 0 === $anchors->length || ! $has_either ) {
						$element->parentNode->removeChild( $element );
						continue;
					}
				}

				// If this is a table element with .noptin-image-block__wrapper class,
				// Remove it if the inner img tag has no src attribute.
				if ( $element->hasAttribute( 'class' ) && false !== strpos( $element->getAttribute( 'class' ), 'noptin-image-block__wrapper' ) ) {
					$images = $element->getElementsByTagName( 'img' );
					if ( 0 === $images->length || ! $images->item( 0 )->hasAttribute( 'src' ) || empty( $images->item( 0 )->getAttribute( 'src' ) ) ) {
						$element->parentNode->removeChild( $element );
						continue;
					}
				}
			}

			// Move padding styles from button links to wrapper td
			if ( 'a' === $element->nodeName && $element->hasAttribute( 'class' ) && false !== strpos( $element->getAttribute( 'class' ), 'noptin-button-link' ) ) {
				$style = $element->getAttribute( 'style' );

				if ( ! empty( $style ) ) {
					$padding_styles = array();

					// Match all padding styles
					if ( preg_match( '/padding-top:[^;]+;/', $style, $matches ) ) {
						$padding_styles[] = $matches[0];
					}
					if ( preg_match( '/padding-right:[^;]+;/', $style, $matches ) ) {
						$padding_styles[] = $matches[0];
					}
					if ( preg_match( '/padding-bottom:[^;]+;/', $style, $matches ) ) {
						$padding_styles[] = $matches[0];
					}
					if ( preg_match( '/padding-left:[^;]+;/', $style, $matches ) ) {
						$padding_styles[] = $matches[0];
					}
					if ( preg_match( '/padding:[^;]+;/', $style, $matches ) ) {
						$padding_styles[] = $matches[0];
					}

					// Remove padding styles from link
					foreach ( $padding_styles as $padding ) {
						$style = str_replace( $padding, '', $style );
					}

					// Backwards compatibility:- Remove word-break: break-word;
					$style = str_replace( 'word-break: break-word;', '', $style );

					// Backwards compatibility:- Remove background-color.
					if ( preg_match( '/background-color:[^;]+;/', $style, $matches ) ) {
						$style = str_replace( $matches[0], '', $style );
					}

					$element->setAttribute( 'style', $style );

					// Add padding styles to wrapper td
					if ( ! empty( $padding_styles ) ) {
						$parent = $element->parentNode;
						while ( $parent && 'td' !== $parent->nodeName ) {
							$parent = $parent->parentNode;
						}

						/** @var \DOMElement $parent */
						if ( $parent && $parent->hasAttribute( 'class' ) && false !== strpos( $parent->getAttribute( 'class' ), 'noptin-button-link__wrapper' ) ) {
							$td_style = $parent->getAttribute( 'style' );
							$td_style = rtrim( $td_style, ';' );
							foreach ( $padding_styles as $padding ) {
								// Extract property name (e.g. padding-top)
								if ( preg_match( '/^([^:]+):/', $padding, $matches ) ) {
									$td_style = preg_replace( '/' . preg_quote( $matches[1], '/' ) . ':[^;]+;/', '', $td_style );
									$td_style = rtrim( $td_style, ';' ) . ';' . $padding;
								}
							}
							$parent->setAttribute( 'style', $td_style );
						}
					}
				}
			}

			// Remove target="_blank" from links.
			if ( 'a' === $element->nodeName && $element->hasAttribute( 'target' ) ) {
				$element->removeAttribute( 'target' );
			}

			// Unwrap any p tags that contain block elements.
			if ( 'p' === $element->nodeName && $element->hasChildNodes() ) {
				$has_block = false;

				foreach ( $element->childNodes as $child ) {
					if ( in_array( $child->nodeName, array( 'div', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table' ), true ) ) {
						$has_block = true;
						break;
					}
				}

				if ( $has_block ) {
					$fragment = $doc->createDocumentFragment();
					while ( $element->firstChild ) {
						$fragment->appendChild( $element->firstChild );
					}
					$element->parentNode->replaceChild( $fragment, $element );
				}
			}

			// Fix image display on Outlook.
			if ( 'img' === $element->nodeName && ! $element->hasAttribute( 'width' ) ) {
				$width = '100%';

				// Check if the image is inside a .noptin-column element
				$parent = $element->parentNode;
				while ( $parent ) {
					/** @var \DOMElement $parent */
					if ( \XML_ELEMENT_NODE === $parent->nodeType && $parent->hasAttribute( 'class' ) ) {
						$parent_classes = explode( ' ', $parent->getAttribute( 'class' ) );
						if ( in_array( 'noptin-column', $parent_classes, true ) && $parent->hasAttribute( 'style' ) ) {
							if ( preg_match( '/width:([^;]+);/', $parent->getAttribute( 'style' ), $matches ) ) {
								$width = $matches[1];
							}
							break;
						}
					}

					// Stop if we reach the body or html element
					if ( in_array( $parent->nodeName, array( 'body', 'html' ), true ) ) {
						break;
					}

					$parent = $parent->parentNode;
				}

				// If width is a percentage, calculate the pixel value based on 600px
				if ( strpos( $width, '%' ) !== false ) {
					$percentage = (float) $width;
					$width_px   = round( ( $percentage / 100 ) * 600 );
					$width      = $width_px . 'px';
				}

				// Set the width attribute on the image
				$element->setAttribute( 'width', trim( str_replace( 'px', '', $width ) ) );
			}

			// Fix section widths on Apple mail.
			if ( 'table' === $element->nodeName && $element->hasAttribute( 'width' ) && $element->hasAttribute( 'style' ) ) {
				$style = $element->getAttribute( 'style' );
				if ( preg_match( '/(?:^|;|\s)width\s*:\s*([^;]+);/', $style, $matches ) ) {
					$style = str_replace( $matches[0], '', $style );

					// Remove max-width from style
					if ( preg_match( '/(?:^|;|\s)max-width\s*:\s*([^;]+);/', $style, $max_width_matches ) ) {
						$style = str_replace( $max_width_matches[0], '', $style );
					}

					// Ensure style ends with semicolon before appending
					$style = rtrim( $style, '; ' );
					if ( ! empty( $style ) ) {
						$style .= '; ';
					}

					$style .= 'width: 100%; max-width: ' . $matches[1] . ';';
					$element->setAttribute( 'style', $style );
				}
			}

			// Check if the class is used in the CSS.
			$is_preview = defined( 'NOPTIN_EMAIL_PREVIEW_MODE' ) && NOPTIN_EMAIL_PREVIEW_MODE;
			if ( $element->hasAttribute( 'class' ) && ! $is_preview ) {
				$class = $element->getAttribute( 'class' );

				// Split the class attribute.
				$classes = empty( $class ) ? array() : explode( ' ', $class );
				$styled  = array();

				// Loop over all classes.
				foreach ( $classes as $class ) {
					if ( isset( $all_classes[ $class ] ) ) {
						$styled[] = $class;
					}
				}

				if ( 0 < count( $styled ) ) {
					$element->setAttribute( 'class', implode( ' ', $styled ) );
				} else {
					$element->removeAttribute( 'class' );
				}
			}

			// Check if the id is used in the CSS.
			if ( $element->hasAttribute( 'id' ) && ! $is_preview ) {
				$id = $element->getAttribute( 'id' );
				if ( ! isset( $ids[ $id ] ) ) {
					// Id is not used, remove it.
					$element->removeAttribute( 'id' );
				}
			}
		}

		// Save the HTML.
		return $doc->saveHTML();
	}

	public function backup_hrefs( $html ) {
		// Check if DOMDocument is available.
		if ( ! class_exists( 'DOMDocument' ) || empty( $html ) ) {
			return $html;
		}

		$doc = $this->load_html_document( $html );

		$xpath    = new \DOMXPath( $doc );
		$elements = $xpath->query( '//*[@href]' );

		if ( empty( $elements ) ) {
			return $html;
		}

		foreach ( $elements as $element ) {
			/** @var \DOMElement $element */
			$href = $element->getAttribute( 'href' );

			// Check if href begins with a question mark and fix it
			if ( ! empty( $href ) && '?' === substr( $href, 0, 1 ) ) {
				// Get the current site URL to prepend
				$site_url = get_site_url();

				// Append the query string to the site URL
				$href = trailingslashit( $site_url ) . $href;
				$element->setAttribute( 'href', $href );
			}

			$element->setAttribute( 'data-href', wp_kses_bad_protocol( $href, wp_allowed_protocols() ) );
			$element->removeAttribute( 'href' );
		}

		return $doc->saveHTML();
	}

	public function clean_style_tags( $html ) {
		$html = str_replace( '#noptin-email-content .main-content-wrapper .noptin-button-link,', '', $html );
		return $html;
	}

	public function restore_hrefs( $html ) {
		// Check if DOMDocument is available.
		if ( ! class_exists( 'DOMDocument' ) || empty( $html ) ) {
			return $html;
		}

		$new_html = preg_replace_callback(
			'/<a(.*?)data-href=["\'](.*?)["\'](.*?)>/mi',
			function ( $matches ) {
				return "<a{$matches[1]}href=\"{$matches[2]}\"{$matches[3]}>";
			},
			$html
		);

		return empty( $new_html ) ? $html : $new_html;
	}

	public function add_class_to_clickable_links( $content ) {

		// Use regex to add the class to all links that start with http.
		$content = preg_replace_callback(
			'/<a\s+href=["\'](http[^"\']*)["\']([^>]*)>(http[^<]*)<\/a>/i',
			function ( $matches ) {
				// Add the class to the anchor tag.
				return sprintf(
					'<a href="%s" %s class="noptin-raw-link">%s</a>',
					esc_url( $matches[1] ),
					$matches[2],
					esc_html( $matches[3] )
				);
			},
			$content
		);

		return $content;
	}

	/**
	 * Fix any duplicate http in links, can happen due to merge tags
	 *
	 * @param string $content
	 * @return string
	 */
	public function fix_links_with_double_http( $content ) {
		$content = str_replace( '"http://http://', '"http://', $content );
		$content = str_replace( '"https://https://', '"https://', $content );
		$content = str_replace( '"http://https://', '"https://', $content );
		$content = str_replace( '"https://http://', '"http://', $content );
		return $content;
	}

	/**
	 * Adds UTM parameters to links in the email.
	 *
	 * @param string $content The email content.
	 * @return string
	 */
	public function add_utm_parameters( $content ) {

		// Abort if globally disabled.
		if ( ! get_noptin_option( 'add_utm_params', true ) ) {
			return $content;
		}

		// Check if UTM parameters are disabled for this campaign.
		if ( $this->campaign instanceof Email && $this->campaign->get( 'disable_utm_params' ) ) {
			return $content;
		}

		// Replace URLs with new ones that include UTM parameters.
		$_content = preg_replace_callback(
			'/<a(.*?)href=["\'](.*?)["\'](.*?)>/mi',
			array( $this, 'add_utm_parameters_callback' ),
			$content
		);

		// Abort if the preg_replace failed.
		if ( empty( $_content ) ) {
			return $content;
		}

		return $_content;
	}

	/**
	 * Callback for adding UTM parameters to links.
	 *
	 * @param array $matches
	 * @return string
	 */
	public function add_utm_parameters_callback( $matches ) {

		// Get the URL.
		$url = str_replace( '&amp;', '&', $matches[2] );

		// Skip non-http(s) URLs and action page URLs.
		if ( ! preg_match( '/^https?:\/\//i', $url ) || noptin_is_action_url( $url ) ) {
			return $matches[0];
		}

		// Get UTM parameters.
		$utm_params = $this->get_utm_params();

		// Skip if no UTM parameters to add.
		if ( empty( $utm_params ) ) {
			return $matches[0];
		}

		// Parse the URL.
		$query = wp_parse_url( $url, PHP_URL_QUERY );

		// Parse existing query string.
		$query_params = array();
		if ( ! empty( $query ) ) {
			wp_parse_str( $query ?? '', $query_params );
		}

		// Only add UTM parameters that are not already present.
		$params_to_add = array_diff_key( $utm_params, $query_params );

		// If no params to add, return original.
		if ( empty( $params_to_add ) ) {
			return $matches[0];
		}

		// Add the new parameters to the URL.
		$url = sanitize_url( add_query_arg( $params_to_add, $url ) );

		// Return the modified anchor tag.
		$pre  = $matches[1];
		$post = $matches[3];
		return "<a $pre href='$url' $post >";
	}

	/**
	 * Gets UTM parameters for the current campaign.
	 *
	 * @return array
	 */
	private function get_utm_params() {

		// Default UTM parameters.
		$utm_params = array(
			'utm_source' => 'noptin',
			'utm_medium' => 'email',
		);

		// Check for campaign-specific overrides.
		if ( $this->campaign instanceof Email ) {
			$utm_params['utm_campaign'] = $this->campaign->name;

			foreach ( $this->campaign->options as $key => $value ) {
				if ( strpos( $key, 'utm_' ) === 0 && ! empty( $value ) ) {
					$utm_params[ $key ] = $value;
				}
			}
		}

		return array_map( 'rawurlencode', array_filter( $utm_params ) );
	}

	/**
	 * Checks if we can track the current campaign.
	 *
	 * @return bool
	 */
	public function can_track() {

		// Abort if we have no recipient or tracking is disabled for this campaign...
		if ( empty( $this->recipient ) || empty( $this->track ) ) {
			return false;
		}

		// ... or store wide.
		$track_campaign_stats = get_noptin_option( 'track_campaign_stats', true );
		if ( empty( $track_campaign_stats ) ) {
			return false;
		}

		return apply_filters( 'noptin_can_track_campaign', true, $this );
	}

	/**
	 * Makes campaign links trackable.
	 *
	 * @param string $content The email content.
	 */
	public function make_links_trackable( $content ) {

		// Abort if tracking is disabled.
		if ( ! $this->can_track() ) {
			return $content;
		}

		// Replace URLs with new trackable ones.
		$_content = preg_replace_callback(
			'/<a(.*?)href=["\'](.*?)["\'](.*?)>/mi',
			array( $this, 'make_links_trackable_callback' ),
			$content
		);

		// Abort if the preg_replace failed.
		if ( empty( $_content ) ) {
			return $content;
		}

		// Returned the new content.
		return $_content;
	}

	/**
	 * Callback for making campaign links trackable.
	 *
	 * @param array $matches
	 */
	public function make_links_trackable_callback( $matches ) {

		// Prepare base tracking url && args.
		$url = \Hizzle\Noptin\Core\Dynamic_Content_Tags::restore_literals( $matches[2] );
		$url = str_replace( '&amp;', '&', $url );

		// Skip action page URLs.
		if ( ! noptin_is_action_url( $url ) ) {
			$args = array_merge(
				$this->recipient,
				array( 'to' => $url )
			);

			$url = get_noptin_action_url( 'email_click', noptin_encrypt( wp_json_encode( $args ) ) );
		}

		$pre  = $matches[1];
		$post = $matches[3];
		return "<a $pre href='$url' $post >";
	}

	/**
	 * Retrieves email styles.
	 *
	 * @return string
	 */
	public function get_email_styles() {

		ob_start();
		get_noptin_template( 'email-templates/email-styles.php', array( 'generator' => $this ) );
		$styles = ob_get_clean();

		// Fetch portion between <style> tags.
		preg_match( '/<style[^>]*>(.*?)<\/style>/s', $styles, $matches );

		if ( ! empty( $matches[1] ) ) {
			$styles = $matches[1];
		}

		return $styles;
	}

	/**
	 * Separate top-level stylesheet rules that cannot be applied to an element.
	 * Otherwise the selector parser treats an import and the next selector as one.
	 *
	 * @param string $css       Stylesheet to inline.
	 * @param array  $preserved Rules to emit, or placeholders mapped to their original CSS.
	 * @param bool   $embedded  Whether the stylesheet is already part of the HTML.
	 * @return string
	 */
	private function extract_stylesheet_rules( $css, &$preserved, $embedded = false ) {
		if ( false === stripos( $css, '@import' ) && false === stripos( $css, '@font-face' ) && false === stripos( $css, '@media' ) ) {
			return $css;
		}

		// Skip comments, quoted text and nested blocks. A URL can contain semicolons
		// (Google Fonts weight lists) and must be consumed before looking for ';'.
		$pattern = <<<'REGEX'
~
(?(DEFINE)
	(?<string> "(?:\\.|[^"\\]++)*+" | '(?:\\.|[^'\\]++)*+' )
	(?<comment> /\* .*? \*/ )
	(?<block> \{ (?: (?&string) | (?&comment) | (?&block) | [^{}"'/]++ | /(?!\*) )*+ \} )
)
(?: (?&comment) | (?&string) | (?&block) ) (*SKIP)(*F)
| (?<import> @import\s* (?: (?&string) | url\(\s*(?: (?&string) | [^(){}"']++ )\s*\) ) [^;{}]*+ ; )
| (?: @font-face\s* | @media\b [^{};]*+ ) (?&block)
~isx
REGEX;
		$imports = array();
		$blocks  = array();
		$inline  = preg_replace_callback(
			$pattern,
			/** Collect each rule once, keeping it out of the inline selector list. */
			static function ( $match ) use ( &$imports, &$blocks, $embedded, &$preserved ) {
				if ( $embedded ) {
					$key               = '/*' . wp_unique_id( 'noptin-css-' ) . '*/';
					$preserved[ $key ] = $match[0];
					return $key;
				}

				// HTML style elements are raw text, so guard against premature closing tags.
				$rule = str_ireplace( '</style', '\3c /style', $match[0] );
				if ( ! empty( $match['import'] ) ) {
					$imports[] = $rule;
				} else {
					$blocks[] = $rule;
				}
				return '';
			},
			$css
		);
		if ( null === $inline ) {
			return $css;
		}

		// CSS requires imports to precede all other rules in their stylesheet.
		if ( ! $embedded ) {
			$preserved = array_merge( $imports, $blocks );
		}
		return $inline;
	}

	/**
	 * Apply inline styles to dynamic content.
	 *
	 * @param string|null $content
	 * @return string
	 */
	public function inline_styles( $content ) {

		// Abort if no content.
		if ( empty( $content ) ) {
			return $content;
		}

		$content = apply_filters( 'noptin_content_pre_inline_styles', $content, $this );

		// Use preg_replace to remove the CSS comments.
		$content = preg_replace( '/\/\*.*?\*\//s', '', $content );

		// Check if mbstring extension is loaded.
		if ( ! extension_loaded( 'mbstring' ) || ! function_exists( 'mb_encode_numericentity' ) ) {
			return $content;
		}

		// Maybe abort early.
		if ( ! class_exists( 'DOMDocument' ) ) {
			return $content;
		}

		// Base styles.
		$styles = $this->get_email_styles();

		try {

			$inliner   = new CssToInlineStyles\CssToInlineStyles();
			$preserved = array();
			$styles    = $this->extract_stylesheet_rules( $styles, $preserved );

			// Keep embedded rules in their original style element (including its media
			// attribute), but hide them from the inliner's selector parser.
			$embedded = array();
			$input    = $content;
			if ( preg_match( '/@(?:import|media|font-face)\b/i', $content ) ) {
				$input = preg_replace_callback(
					'~(<style\b[^>]*>)(.*?)(</style>)~is',
					/** Restore the original stylesheet after its ordinary rules have been inlined. */
					function ( $match ) use ( &$embedded ) {
						return $match[1] . $this->extract_stylesheet_rules( $match[2], $embedded, true ) . $match[3];
					},
					$content
				) ?? $content;
			}

			$html = $inliner->convert( $input, $styles );
			if ( $embedded ) {
				$html = strtr( $html, $embedded );
			}
			if ( ! $preserved ) {
				return $html;
			}

			// Media conditions must be evaluated by the client, never applied globally.
			$style = '<style type="text/css">' . implode( "\n", $preserved ) . '</style>';
			$pos   = stripos( $html, '</head>' );
			if ( false === $pos && preg_match( '/<body\b[^>]*>/i', $html, $body, PREG_OFFSET_CAPTURE ) ) {
				$pos = $body[0][1] + strlen( $body[0][0] );
			}
			return substr_replace( $html, $style, false === $pos ? 0 : $pos, 0 );
		} catch ( \Exception $e ) {
			log_noptin_message( $e->getMessage() );
			return $content;
		} catch ( \Symfony\Component\CssSelector\Exception\SyntaxErrorException $e ) {
			log_noptin_message( $e->getMessage() );
			return $content;
		}
	}

	/**
	 * Injects tracking pixel before closing </body> tag
	 *
	 * @param string $content
	 * @return string
	 */
	public function inject_tracking_pixel( $content ) {

		// Only track if it is permitted.
		if ( $this->can_track() ) {
			$tracker = $this->get_tracker();
			$count   = 0;
			$tracked = preg_replace_callback(
				'/<\/body[^>]*>/i',
				function ( $matches ) use ( $tracker ) {
					return $tracker . $matches[0];
				},
				$content,
				1,
				$count
			);

			// Raw HTML can be a fragment without a closing body tag.
			if ( 0 === $count || null === $tracked ) {
				return $content . $tracker;
			}

			return $tracked;
		}

		return $content;
	}

	/**
	 * Returns the code used to track email opens.
	 *
	 * @since 1.7.0
	 */
	protected function get_tracker() {
		$url = get_noptin_action_url( 'email_open', noptin_encrypt( wp_json_encode( $this->recipient ) ) );
		return '<img src="' . esc_url( $url ) . '" height="1" width="1" alt="" style="border:0;display:inline">';
	}

	/**
	 * Injects preheader HTML after opening <body> tag
	 *
	 * @since 1.7.0
	 * @param string $content
	 * @return string
	 */
	public function inject_preheader( $content ) {

		// Ensure a preview text is set.
		if ( ! empty( $this->preview_text ) ) {
			return preg_replace_callback(
				'/<body[^>]*>/',
				function ( $matches ) {
					return $matches[0] . '<div class="preheader" style="display: none !important; max-width: 0; max-height: 0; overflow: hidden; font-size: 1px; line-height: 1px; color: #fff; opacity: 0;">' . esc_html( $this->preview_text ) . '</div>';
				},
				$content,
				1
			);
		}

		return $content;
	}

	/**
	 * Don't auto-p wrap merge tags that stand alone
	 *
	 * Ensures that merge tags are not wrapped in `<p>...</p>`.
	 *
	 * @since 1.0.0
	 *
	 * @global array $shortcode_tags
	 *
	 * @param string $content The content.
	 * @return string The filtered content.
	 */
	public static function merge_tags_unautop( $content, $is_blocks = false ) {

		$spaces = wp_spaces_regexp();

		// phpcs:disable Squiz.Strings.ConcatenationSpacing.PaddingFound,WordPress.WhiteSpace.PrecisionAlignment.Found -- don't remove regex indentation
		$pattern =
			'/'
			. '<p>'                              // Opening paragraph.
			. '(?:' . $spaces . ')*+'            // Optional leading whitespace.
			. '('                                // 1: The shortcode.
			.     '\\[\\[(.*?)\\]\\]'
			. ')'
			. '(?:' . $spaces . ')*+'            // Optional trailing whitespace.
			. '<\\/p>'                           // Closing paragraph.
			. '/';
		// phpcs:enable

		if ( $is_blocks ) {
			return preg_replace( $pattern, "<!-- wp:html -->$1<!-- /wp:html -->\n", $content );
		}

		return preg_replace( $pattern, "$1\n", $content );
	}

	/**
	 * At the moment rgb() is not allowed to use in the style attribute. `style="color:rgb(0,0,0);"` gets
	 * sanitized if you use wp_kses. We hook into safecss_filter_attr_allow_css to allow for rgb. The code
	 * follows the precedent WordPress sets for the usage of var(), calc() etc. in safecss_filter_attr()
	*/
	public static function allow_rgb_in_css( $allowed, $css_string ) {
		if ( $allowed ) {
			return (bool) $allowed;
		}

		$css_string = preg_replace(
			'/\b(?:rgb|rgba)(\((?:[^()]|(?1))*\))/',
			'',
			$css_string
		);

		return ! preg_match( '%[\\\(&=}]|/\*%', $css_string );
	}

	/**
	 * Fully sanitize a style attribute value securely.
	 *
	 * @param string $style_attribute Raw style attribute value.
	 * @return string Sanitized safe style attribute.
	 */
	private function sanitize_inline_css( $style_attribute ) {
		$sanitized_styles = array();

		// Split multiple CSS declarations.
		$declarations = explode( ';', $style_attribute );

		foreach ( $declarations as $declaration ) {
			$declaration = trim( $declaration );

			if ( empty( $declaration ) || strpos( $declaration, ':' ) === false ) {
				continue;
			}

			list( $property, $value ) = explode( ':', $declaration, 2 );

			$property = trim( strtolower( $property ) );
			$value    = trim( $value );

			if ( '' === $property || '' === $value ) {
				continue;
			}

			// Basic protocol cleaning inside url()
			$value = preg_replace( '/url\(\s*[\'"]?\s*(javascript|vbscript|data)\s*:/i', 'url(', $value );

			// Very basic value cleaning (prevent expressions)
			if ( stripos( $value, 'expression(' ) !== false ) {
				continue; // Dangerous old IE expression detected, skip this rule.
			}

			// Rebuild safe style.
			$sanitized_styles[] = "{$property}: {$value}";
		}

		return implode( '; ', $sanitized_styles );
	}
}
