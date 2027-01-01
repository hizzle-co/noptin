<?php

namespace Hizzle\Noptin\Emails;

defined( 'ABSPATH' ) || exit;

/** Resolve portable template fields before the editor loads a campaign. */
class Template_Placeholders {
	/** Recognize both bracket spellings supported by the email renderer. */
	private static function has_placeholder( $content ) {
		return is_string( $content ) && preg_match( '/(?:\[\[|&#91;&#91;)placeholder(?=\s|\]|&#93;)/i', $content );
	}

	/**
	 * Collect the first valid mapping for each portable field.
	 *
	 * @param string|Email $type    Campaign or email type.
	 * @param string       $subtype Subtype when passing a type name.
	 * @return array
	 */
	public static function mappings( $type, $subtype = '' ) {
		$tags = array();
		foreach ( get_noptin_email_type_merge_tags( $type, $subtype ) as $field ) {
			foreach ( $field['placeholders'] ?? array() as $key => $tag ) {
				if ( is_string( $tag ) && '' !== $tag && ! isset( $tags[ $key ] ) ) {
					$tags[ $key ] = $tag;
				}
			}
		}

		return $tags;
	}

	/** Resolve placeholders for an email object or a type and subtype. */
	public static function apply( $content, $type, $subtype = '' ) {
		if ( ! self::has_placeholder( $content ) ) {
			return $content;
		}

		$tags    = self::mappings( $type, $subtype );
		$regex   = noptin_get_merge_tag_regex( '[[', ']]', array( 'placeholder' ) );
		$replace = static function ( $match ) use ( $tags ) {
			$args = noptin_parse_merge_tag_attributes( $match );
			$key  = $args['key'] ?? '';

			return $tags[ $key ] ?? $args['fallback'] ?? $args['sample'] ?? '';
		};

		// Replace decoded block values so quotes in mapped tags survive JSON serialization.
		// Bypass block_parser_class so other renderers cannot preprocess the imported design.
		$blocks = ( new \WP_Block_Parser() )->parse( $content );
		array_walk_recursive(
			$blocks,
			static function ( &$value ) use ( $regex, $replace ) {
				if ( self::has_placeholder( $value ) ) {
					$value = preg_replace_callback( $regex, $replace, $value ) ?? $value;
				}
			}
		);
		$content = serialize_blocks( $blocks );

		// Reject malformed or recursive placeholders before delivery.
		if ( self::has_placeholder( $content ) ) {
			return new \WP_Error(
				'noptin_invalid_placeholder',
				'This template contains an invalid placeholder. Check its syntax or choose another template.',
				array( 'status' => 400 )
			);
		}

		return $content;
	}
}
