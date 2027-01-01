<?php

namespace Hizzle\Noptin\Emails\Generate;

defined( 'ABSPATH' ) || exit;

/** Calculate Outlook fallback widths from the inlined email layout. */
final class Image_Widths {
	private const DEFAULT_WIDTH     = 600;
	private const DEFAULT_FONT_SIZE = 16;

	/** Set missing widths before cleanup rewrites table styles and removes classes. */
	public static function apply( \DOMDocument $doc ) {
		$layouts = new \SplObjectStorage();
		foreach ( $doc->getElementsByTagName( 'img' ) as $image ) {
			if ( ! $image->hasAttribute( 'width' ) ) {
				$width = self::layout( $image, $layouts )['width'] ?? self::DEFAULT_WIDTH;
				$image->setAttribute( 'width', (string) max( 1, round( $width ) ) );
			}
		}
	}

	/**
	 * Resolve each shared ancestor once. Full-width wrappers stay unconstrained
	 * until the section supplies a size, which may be wider than the default.
	 */
	private static function layout( \DOMElement $element, \SplObjectStorage $layouts ) {
		if ( $layouts->offsetExists( $element ) ) {
			return $layouts[ $element ];
		}

		$parent          = $element->parentNode instanceof \DOMElement ? self::layout( $element->parentNode, $layouts ) : array();
		$width           = $parent['width'] ?? null;
		$base            = $width ?? self::DEFAULT_WIDTH;
		$styles          = self::layout_styles( $element->getAttribute( 'style' ) );
		$styles['width'] = $styles['width'] ?? $element->getAttribute( 'width' );

		// For font-size itself, both em and % refer to the inherited font size.
		$inherited = $parent['font'] ?? self::DEFAULT_FONT_SIZE;
		$root      = $parent['root'] ?? self::DEFAULT_FONT_SIZE;
		$font      = self::pixels( $styles['font-size'] ?? '', $inherited, $inherited, $root ) ?? $inherited;
		if ( 'html' === $element->nodeName ) {
			$root = $font;
		}

		foreach ( array( 'width', 'max-width' ) as $key ) {
			$value = $styles[ $key ] ?? '';
			if ( '' === $value || '100%' === $value ) {
				continue;
			}
			$size = self::pixels( $value, $base, $font, $root );
			if ( null !== $size ) {
				$width = min( $width ?? $size, $size );
			}
		}

		// Horizontal percentage spacing is relative to the containing block.
		foreach ( array( 'padding-left', 'padding-right', 'margin-left', 'margin-right' ) as $key ) {
			$space = self::pixels( $styles[ $key ] ?? '', $base, $font, $root );
			if ( $space > 0 ) {
				$width = max( 0, ( $width ?? $base ) - $space );
			}
		}

		$layouts[ $element ] = compact( 'width', 'font', 'root' );
		return $layouts[ $element ];
	}

	/** Convert supported lengths to CSS pixels, keeping fractional values until the final image width. */
	private static function pixels( $value, $base, $font, $root ) {
		if ( ! preg_match( '/^(\d*\.?\d+)(px|%|em|rem|pt)?$/i', trim( $value ), $match ) ) {
			return null;
		}

		$pixels = (float) $match[1];
		switch ( strtolower( $match[2] ?? '' ) ) {
			case '%':
				$pixels = $base * ( $pixels / 100 );
				break;
			case 'em':
				$pixels *= $font;
				break;
			case 'rem':
				$pixels *= $root;
				break;
			case 'pt':
				$pixels *= 96 / 72;
				break;
		}
		return is_finite( $pixels ) ? $pixels : null;
	}

	/** Expand spacing shorthands in declaration order so later side overrides win. */
	private static function layout_styles( $style ) {
		$styles = array();
		foreach ( explode( ';', $style ) as $declaration ) {
			if ( ! preg_match( '/^\s*(font-size|width|max-width|(?:padding|margin)(?:-left|-right)?)\s*:\s*([^!;]+)/i', $declaration, $match ) ) {
				continue;
			}
			$key   = strtolower( $match[1] );
			$value = trim( $match[2] );
			if ( 'padding' === $key || 'margin' === $key ) {
				$parts                    = preg_split( '/\s+/', $value );
				$styles[ $key . '-right' ] = $parts[1] ?? $parts[0];
				$styles[ $key . '-left' ]  = $parts[3] ?? $styles[ $key . '-right' ];
			} else {
				$styles[ $key ] = $value;
			}
		}
		return $styles;
	}
}
