<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Plain-text alternatives retain meaningful content and remove non-content markup. */
class Test_Plain_Text_Content extends Noptin_Regression_Test_Case {
	/**
	 * Email bodies and the content a text-only reader must receive.
	 *
	 * @return array HTML, required fragments, and excluded fragments.
	 */
	public static function content_cases() {
		return array(
			'empty' => array( '', array(), array() ),
			'zero' => array( '0', array( '0' ), array() ),
			'plain' => array( 'A plain message', array( 'A plain message' ), array() ),
			'unicode' => array( '<p>Zoë 東京 &amp; Café</p>', array( 'Zoë 東京 & Café' ), array( '<p>' ) ),
			'entities' => array( '<p>&quot;News&quot; &#91;literal&#93; &lt;sample&gt;</p>', array( '"News"', '[literal]', '<sample>' ), array( '&quot;' ) ),
			'non-content' => array( '<head><style>.secret{color:red}</style><title>Hidden title</title></head><script>alert("bad")</script><p>Visible message</p>', array( 'Visible message' ), array( 'alert(', 'color:red', 'Hidden title', '<script>' ) ),
			'paragraphs' => array( '<p>First paragraph</p><p>Second paragraph</p>', array( "First paragraph\n", 'Second paragraph' ), array( '<p>' ) ),
			'list' => array( '<ul><li>First item</li><li>Second item</li></ul>', array( '* First item', '* Second item' ), array( '<li>' ) ),
			'link' => array( '<a href="https://example.test/article">Read article</a>', array( 'Read article', 'https://example.test/article' ), array( '<a ' ) ),
			'query-link' => array( '<a href="https://example.test/a?one=1&amp;two=2">Open</a>', array( 'https://example.test/a?one=1&two=2' ), array( '&amp;' ) ),
			'email-link' => array( '<a href="mailto:help@example.test">Contact us</a>', array( 'Contact us' ), array( 'mailto:' ) ),
			'fragment-link' => array( '<a href="#section">Jump</a>', array( 'Jump' ), array( '[#section]' ) ),
			'image-alt' => array( '<img src="https://example.test/a.jpg" alt="Caf&eacute; &amp; tea">', array( 'Café & tea' ), array( '<img' ) ),
			'preformatted' => array( "<pre>line one\n  line two</pre>", array( 'line one', '  line two' ), array( '<pre>' ) ),
			'blockquote' => array( '<blockquote><p>A quoted message</p></blockquote>', array( 'A quoted message' ), array( '<blockquote>' ) ),
			'malformed-fragment' => array( '<p>Hello <b>world', array( 'Hello', 'world' ), array( '<b>' ) ),
			'literal-data' => array( '<p>[[subscriber.name]] [not_a_shortcode] {literal}</p>', array( '[[subscriber.name]]', '[not_a_shortcode]', '{literal}' ), array() ),
		);
	}

	/**
	 * Verify the public conversion API rather than only the MIME transport wrapper.
	 *
	 * @dataProvider content_cases
	 * @param string $html Source body.
	 * @param array  $required Required text fragments.
	 * @param array  $excluded Removed fragments.
	 */
	public function test_text_alternative_content( $html, $required, $excluded ) {
		$text = noptin_convert_html_to_text( $html );
		// Non-breaking spaces deliberately preserve indentation in preformatted/quoted text.
		$text = str_replace( "\xc2\xa0", " ", $text );
		$this->assertIsString( $text );
		foreach ( $required as $value ) { $this->assertStringContainsString( $value, $text ); }
		foreach ( $excluded as $value ) { $this->assertStringNotContainsString( $value, $text ); }
		if ( '' === $html ) { $this->assertSame( '', $text ); }
	}

	/** Converting a body must restore the caller's multibyte encoding. */
	public function test_conversion_restores_encoding_and_reusable_converter_state() {
		$encoding = mb_internal_encoding();
		try {
			mb_internal_encoding( 'ISO-8859-1' );
			$this->assertStringContainsString( 'Café', noptin_convert_html_to_text( '<p>Caf&eacute;</p>' ) );
			$this->assertSame( 'ISO-8859-1', mb_internal_encoding() );
		} finally { mb_internal_encoding( $encoding ); }
		$converter = new \Hizzle\Noptin\Emails\Generate\HTML_To_Text( '<a href="https://example.test/first">First</a>' );
		$first = $converter->getText();
		$this->assertSame( $first, $converter->getText() );
		$converter->setHtml( '<p>Second body</p>' );
		$this->assertStringContainsString( 'Second body', $converter->getText() );
		$this->assertStringNotContainsString( 'https://example.test/first', $converter->getText() );
	}
}
