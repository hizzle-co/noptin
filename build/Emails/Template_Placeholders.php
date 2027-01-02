<?php

namespace Hizzle\Noptin\Emails;

use Hizzle\Noptin\Objects\Digest;
use Hizzle\Noptin\Objects\Store;

defined( 'ABSPATH' ) || exit;

/** Resolve portable template fields before the editor loads a campaign. */
class Template_Placeholders {
	const COLLECTION_BLOCK = 'noptin/noptin-placeholder-collection';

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
		return self::field_mappings( get_noptin_email_type_merge_tags( $type, $subtype ) );
	}

	/** Only direct relationships are populated by the list shortcode for each row. */
	public static function collection_mappings( $collection ) {
		$fields = Store::smart_tags( $collection->type, true );
		foreach ( $collection->provides as $related ) {
			if ( Store::get( $related ) ) {
				$fields += Store::smart_tags( $related, true );
			}
		}

		return self::field_mappings( $collection->add_template_placeholders( $fields ) );
	}

	/** Collect the first available replacement for each portable key. */
	private static function field_mappings( $fields ) {
		$tags = array();
		foreach ( $fields as $field ) {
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
		$has_collection = is_string( $content ) && has_block( self::COLLECTION_BLOCK, $content );
		if ( ! $has_collection && ! self::has_placeholder( $content ) ) {
			return $content;
		}

		// Parse without third-party block_parser_class filters that can preprocess imported designs.
		$blocks = ( new \WP_Block_Parser() )->parse( $content );

		$collection = $has_collection ? Digest::collection_for( $type, $subtype ) : null;
		if ( ! self::resolve_blocks( $blocks, self::mappings( $type, $subtype ), $collection ) ) {
			return new \WP_Error( 'noptin_incompatible_collection', 'Choose a template compatible with this digest.', array( 'status' => 400 ) );
		}

		$content = serialize_blocks( $blocks );
		if ( self::has_placeholder( $content ) ) {
			return new \WP_Error(
				'noptin_invalid_placeholder',
				'This template contains an invalid placeholder. Check its syntax or choose another template.',
				array( 'status' => 400 )
			);
		}

		return $content;
	}

	/** Convert each portable list and its single row to the installed collection's editor blocks. */
	private static function resolve_blocks( &$blocks, $tags, $collection ) {
		foreach ( $blocks as &$block ) {
			if ( self::COLLECTION_BLOCK !== $block['blockName'] ) {
				// serialize_blocks() uses these two arrays and the child blocks, not innerHTML.
				self::replace_fields( $block['attrs'], $tags );
				self::replace_fields( $block['innerContent'], $tags );
				if ( ! empty( $block['innerBlocks'] ) && ! self::resolve_blocks( $block['innerBlocks'], $tags, $collection ) ) {
					return false;
				}
				continue;
			}
			if ( ! $collection || 1 !== count( $block['innerBlocks'] ) || self::COLLECTION_BLOCK . '-template' !== $block['innerBlocks'][0]['blockName'] ) {
				return false;
			}

			$name  = $collection->plural_type();
			$slug  = preg_replace( '/[^a-z0-9-]/', '-', strtolower( $name ) );
			$query = Digest::get_block_query( $collection );

			$block['blockName']                   = 'noptin/' . $slug;
			$block['innerBlocks'][0]['blockName'] = 'noptin/' . preg_replace( '/[^a-z0-9-]/', '-', strtolower( $collection->type ) ) . '-template';
			unset( $block['attrs']['sampleRecords'] );
			$block['attrs']['query']       = $query;
			$block['attrs']['skipOnEmpty'] = true;

			// Match collection/save.tsx. Only replace the list wrapper, never the authored row markup.
			$columns = max( 1, min( 4, (int) ( $block['attrs']['columns'] ?? 1 ) ) );
			$stack   = ( $block['attrs']['isStackedOnMobile'] ?? true ) ? 'yes' : 'no';
			$open    = '[noptin_' . $name . '_list query="' . esc_html( Digest::query_string( $query ) ) . '" columns=' . $columns . ' responsive=' . $stack . ' skiponempty=yes]';
			foreach ( $block['innerContent'] as &$part ) {
				if ( is_string( $part ) ) {
					$part = str_replace(
						array( 'wp-block-noptin-noptin-placeholder-collection', '[/noptin_noptin_placeholder_collection_list]' ),
						array( 'wp-block-noptin-' . $slug, '[/noptin_' . $name . '_list]' ),
						$part
					);
					$part = preg_replace( '/\[noptin_noptin_placeholder_collection_list\b[^\]]*\]/', $open, $part );
				}
			}
			unset( $part );
			if ( ! self::resolve_blocks( $block['innerBlocks'], self::collection_mappings( $collection ), null ) ) {
				return false;
			}
		}
		return true;
	}

	/** Replace decoded block values so quotes in mapped tags survive JSON serialization. */
	private static function replace_fields( &$blocks, $tags ) {
		if ( empty( $blocks ) ) {
			return;
		}
		$regex   = noptin_get_merge_tag_regex( '[[', ']]', array( 'placeholder' ) );
		$replace = static function ( $match ) use ( $tags ) {
			$args = noptin_parse_merge_tag_attributes( $match );
			$key  = $args['key'] ?? '';

			return $tags[ $key ] ?? $args['fallback'] ?? $args['sample'] ?? '';
		};

		array_walk_recursive(
			$blocks,
			static function ( &$value ) use ( $regex, $replace ) {
				if ( self::has_placeholder( $value ) ) {
					$value = preg_replace_callback( $regex, $replace, $value ) ?? $value;
				}
			}
		);
	}
}
