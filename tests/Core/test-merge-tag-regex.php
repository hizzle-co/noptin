<?php
/** Paired delimiter and attribute regressions for the shared merge tag parser. */
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Core\Dynamic_Content_Tags;

/** Exercise the same shared helpers and protected extension points as production renderers. */
class Test_Merge_Tag_Regex extends Noptin_Regression_Test_Case {
	/** @return array Supported source delimiters and their parser mode. */
	public static function delimiters() {
		return array(
			'braces'   => array( '{', '}', false ),
			'brackets' => array( '[[', ']]', true ),
			'encoded'  => array( '&#91;&#91;', '&#93;&#93;', true ),
		);
	}

	/**
	 * Default attributes, encoded quotes and numeric capture positions are part of the API.
	 *
	 * @dataProvider delimiters
	 */
	public function test_captures_and_attributes( $open, $close, $brackets ) {
		$regex = $brackets ? noptin_get_merge_tag_regex( '[[', ']]' ) : noptin_get_merge_tag_regex( '{', '}' );
		$defaults = array( 'format' => 'day', 'extra' => 'keep' );
		foreach ( array( '"', "'", '&quot;', '&#39;', '\u0022', '\u0027' ) as $quote ) {
			$attrs = ' format=' . $quote . 'full date' . $quote . ' count=0';
			$this->assertSame( 1, preg_match( $regex, $open . 'event.start_date' . $attrs . $close, $match ) );
			$this->assertSame( 'event.start_date', $match[1] );
			$this->assertSame( $match[1], $match['name'] );
			$this->assertSame( $attrs, $match[2] );
			$this->assertSame( $match[2], $match['attributes'] );
			$this->assertSame(
				array( 'format' => 'full date', 'extra' => 'keep', 'count' => '0' ),
				noptin_parse_merge_tag_attributes( $match, $defaults )
			);
		}
		$this->assertSame( 1, preg_match( $regex, $open . 'event.title' . $close, $match ) );
		$this->assertSame( $defaults, noptin_parse_merge_tag_attributes( $match, $defaults ) );
	}

	/**
	 * Only the allowed outer tag is matched. Inner markup is still available to the caller.
	 *
	 * @dataProvider delimiters
	 */
	public function test_allowed_outer_tags_preserve_quoted_children( $open, $close, $brackets ) {
		$regex = $brackets
			? noptin_get_merge_tag_regex( '[[', ']]', array( 'placeholder', 'other.tag' ) )
			: noptin_get_merge_tag_regex( '{', '}', array( 'placeholder', 'other.tag' ) );
		$child = $open . 'name' . $close;
		foreach ( array( '"', "'", '&quot;', '&#039;', '\u0022', '\u0027' ) as $quote ) {
			$attrs = ' key=organizer fallback=' . $quote . 'Hello ' . $child . $quote;
			$outer = $open . 'placeholder' . $attrs . $close;
			$text  = $child . $outer . $open . 'other.tag' . $close;
			$this->assertSame( 2, preg_match_all( $regex, $text, $matches, PREG_SET_ORDER ) );
			$this->assertSame( $outer, $matches[0][0] );
			$this->assertSame( 'placeholder', $matches[0][1] );
			$this->assertSame( $attrs, $matches[0][2] );
			$this->assertSame( 'other.tag', $matches[1]['name'] );
			$this->assertSame(
				array( 'key' => 'organizer', 'fallback' => 'Hello ' . $child ),
				noptin_parse_merge_tag_attributes( $matches[0] )
			);
		}
	}

	/** Quoted alternatives must respect exact names, tag boundaries and paired delimiters. */
	public function test_allowlist_is_literal_and_missing_quotes_fail_closed() {
		$regex = noptin_get_merge_tag_regex( '[[', ']]', array( 'placeholder', 'one.two', 'tag/path', 'a|b' ) );
		$this->assertSame( 4, preg_match_all( $regex, '[[one.two]][[oneXtwo]][[tag/path]][[a]][[b]][[a|b]][[PLACEHOLDER]]', $matches ) );
		$this->assertSame( array( 'one.two', 'tag/path', 'a|b', 'PLACEHOLDER' ), $matches['name'] );
		foreach ( array(
			'[[placeholder_extra]]', '[[placeholder.more]]', '[[placeholder value=[[name]]]]',
			'[[placeholder fallback="[[name&#93;&#93;"]]', '&#91;&#91;placeholder key="title"]]',
			'[[placeholder fallback="[[name]]]]', '[[placeholder fallback="' . str_repeat( 'x', 10000 ),
		) as $invalid ) {
			$this->assertSame( 0, preg_match( $regex, $invalid ) );
		}
		$this->assertSame( 0, preg_match( noptin_get_merge_tag_regex( '[[', ']]', array( '' ) ), '[[name]]' ) );
		$this->assertSame( noptin_get_merge_tag_regex( '[[', ']]' ), noptin_get_merge_tag_regex( '[[', ']]', array() ) );
	}

	/** One scan must return complete tags in source order, including adjacent tags. */
	public function test_bracket_pairs_and_braces_are_separate() {
		$text = '&#91;&#91;first&#93;&#93;[[second]]{third}&#91;&#91;fourth&#93;&#93;';
		$this->assertSame( 3, preg_match_all( noptin_get_merge_tag_regex( '[[', ']]' ), $text, $matches ) );
		$this->assertSame( array( 'first', 'second', 'fourth' ), $matches['name'] );
		$this->assertSame( 1, preg_match_all( noptin_get_merge_tag_regex( '{', '}' ), $text, $matches ) );
		$this->assertSame( array( 'third' ), $matches['name'] );
	}

	/**
	 * The inner value resolves before its parent, including in arrays.
	 *
	 * @dataProvider delimiters
	 */
	public function test_nested_attributes_and_literal_results( $open, $close, $brackets ) {
		$parser = new class() extends Dynamic_Content_Tags {
			/** Expose the protected bracket renderer alongside the default brace renderer. */
			public function brackets( $input ) {
				return $this->replace_with_brackets( $input );
			}
		};
		$method = $brackets ? 'brackets' : 'replace_in_body';
		$parser->add_tag( 'child', array( 'replacement' => 'Chosen value' ) );
		$parser->add_tag( 'parent', array( 'callback' => static function ( $args ) {
			return $args['value'] . ':' . $args['count'];
		} ) );
		$child = $open . 'child' . $close;
		$nested = $open . 'parent value="' . $child . '" count=2' . $close;
		$this->assertSame( array( array( 'Chosen value:2', 0 ) ), $parser->$method( array( array( $nested, 0 ) ) ) );
		$this->assertSame( $open . 'unknown' . $close, $parser->$method( $open . 'unknown' . $close ) );

		$executions = 0;
		$parser->add_tag( 'forbidden', array( 'callback' => static function () use ( &$executions ) {
			++$executions;
			return 'unexpected';
		} ) );
		$payload = $open . 'forbidden' . $close;
		$parser->add_tag( 'child', array( 'replacement' => $payload ) );
		$result = $parser->$method( $parser->$method( $nested ) );
		$this->assertSame( $payload . ':2', Dynamic_Content_Tags::restore_literals( $result ) );
		$this->assertSame( 0, $executions );
	}

	/** Malformed or unsupported delimiters cannot start a tag or swallow a later valid one. */
	public function test_mismatched_and_unclosed_delimiters() {
		$regex = noptin_get_merge_tag_regex( '[[', ']]' );
		foreach ( array(
			'[[bad&#93;&#93;', '&#91;&#91;bad]]', '[[bad value=1&#93;&#93;', '&#91;&#91;bad value=1]]',
			'[[bad}', '{bad]]', '&#x5b;&#x5b;bad&#x5d;&#x5d;', '[[bad ' . str_repeat( 'a ', 5000 ),
		) as $malformed ) {
			$this->assertSame( 0, preg_match( $regex, $malformed ) );
			$this->assertSame( 1, preg_match( $regex, $malformed . '[[valid]]', $match ) );
			$this->assertSame( 'valid', $match['name'] );
		}
		$braces = noptin_get_merge_tag_regex( '{', '}' );
		foreach ( array( '{bad]]', '[[bad}', '{bad', '&#123;bad&#125;', '{bad value=1' ) as $malformed ) {
			$this->assertSame( 0, preg_match( $braces, $malformed ) );
			$this->assertSame( 1, preg_match( $braces, $malformed . '{valid}', $match ) );
			$this->assertSame( 'valid', $match['name'] );
		}
	}
}
