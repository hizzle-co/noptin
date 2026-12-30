<?php
/** Regression tests for web fonts and responsive styles in generated visual emails. */

use Hizzle\Noptin\Emails\Email;
use Hizzle\Noptin\Emails\Generate\Generator as Email_Generator;

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Exercise the complete visual template and HTML post-processing pipeline. */
class Test_Email_Web_Fonts extends Noptin_Regression_Test_Case {

	/** Generate an unsaved campaign without fetching any remote CSS. */
	private function render_email( $css ) {
		$email = new Email( 0 );
		$email->options['custom_css'] = $css . "\nh2 { color: #ff1493 !important; font-family: 'Open Sans', Arial, sans-serif !important; }";
		$generator = new Email_Generator(
			array(
				'type'     => 'visual',
				'campaign' => $email,
				'content'  => '<h2>Heading</h2>',
				'track'    => false,
			)
		);
		$html = $generator->generate();
		$this->assertMatchesRegularExpression( '/<h2\b[^>]*color:\s*#ff1493/i', $html );
		$this->assertMatchesRegularExpression( '/<h2\b[^>]*font-family:\s*[^;]*Open Sans[^;]*Arial, sans-serif/i', $html );
		return $html;
	}

	/** A semicolon in a Google Fonts weight list must not end the import. */
	public function test_import_preserves_next_selector() {
		$rule = '@import url("https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700&display=swap");';
		$html = $this->render_email( $rule );
		$this->assertStringContainsString( $rule, strstr( $html, '</head>', true ) );
		$this->assertSame( 1, substr_count( $html, $rule ) );
	}

	/** Keep separate weights and place all imports before the font definitions. */
	public function test_font_faces_and_import_order() {
		$face = '@font-face { font-family: "Open Sans"; src: url(https://example.org/font.woff2) format("woff2"); font-weight: 400; }';
		$bold = str_replace( array( 'font.woff2', '400' ), array( 'bold.woff2', '700' ), $face );
		$rule = '@import "https://example.org/fonts.css" screen;';
		$html = $this->render_email( $face . $rule . $bold );
		$head = strstr( $html, '</head>', true );
		foreach ( array( $face, $bold, $rule ) as $css ) {
			$this->assertStringContainsString( $css, $head );
			$this->assertSame( 1, substr_count( $html, $css ) );
		}
		$this->assertLessThan( strpos( $head, $face ), strpos( $head, $rule ) );
	}

	/** CSS comments and string literals must not add remote stylesheets. */
	public function test_inert_imports_are_ignored() {
		$html = $this->render_email( '/* @import "https://example.org/comment"; */ .unused { content: \'@import "https://example.org/string";\'; }' );
		$this->assertStringNotContainsString( 'https://example.org/', $html );
	}

	/** A style tag already in the HTML must not be copied into a second tag. */
	public function test_embedded_import_is_not_duplicated() {
		$rule = '@import url(https://example.org/fonts.css);';
		$html = '<html><head><style>' . $rule . 'h2 { color: #ff1493; }</style></head><body><h2>Heading</h2></body></html>';
		$html = ( new Email_Generator() )->inline_styles( $html );
		$this->assertSame( 1, substr_count( $html, $rule ) );
		$this->assertMatchesRegularExpression( '/<h2\b[^>]*color:\s*#ff1493/i', $html );
	}

	/** Keep nested font faces inside their media condition and ignore malformed imports. */
	public function test_nested_rules_are_not_promoted() {
		$media = '@media print { @font-face { font-family: Print; src: url(https://example.org/print); } }';
		$html  = $this->render_email( $media . '@import broken; .unused { color: blue; }' );
		$this->assertStringContainsString( $media, strstr( $html, '</head>', true ) );
		$this->assertSame( 1, substr_count( $html, 'https://example.org/print' ) );
		$this->assertStringNotContainsString( '@import broken', $html );
	}

	/** Without a head, place preserved rules inside the body before its content. */
	public function test_standalone_face_in_body() {
		$face = '@font-face { font-family: Example; src: url(https://example.org/font.woff2); }';
		$email = new Email( 0 );
		$email->options['custom_css'] = $face;
		$generator = new Email_Generator( array( 'campaign' => $email ) );
		$html = $generator->inline_styles( '<html><body class="content"><p>Text</p></body></html>' );
		$this->assertMatchesRegularExpression( '~<body\b[^>]*>\s*<style\b[^>]*>[^<]*' . preg_quote( $face, '~' ) . '[^<]*</style>\s*<p\b~i', $html );
		$this->assertStringNotContainsString( '<head', $html );
	}

	/** Responsive overrides must stay conditional without duplicating ordinary CSS. */
	public function test_media_queries_stay_in_the_head() {
		$media = '@media(max-width: 500px) { h2 { font-size: 37px !important; } p { display: none; } }';
		$html  = $this->render_email( $media );
		$head  = strstr( $html, '</head>', true );
		$this->assertStringContainsString( $media, $head );
		$this->assertSame( 1, substr_count( $html, '37px' ) );
		$this->assertStringNotContainsString( '#ff1493', $head );
		$this->assertStringNotContainsString( '/*noptin-css-', $html );
	}

	/** Already embedded conditions should keep their attributes and position. */
	public function test_embedded_media_query_stays_conditional() {
		$media = '@media(max-width: 500px) { h2 { color: #008844; } }';
		$style = '<style media="screen">' . $media . '</style>';
		$html  = ( new Email_Generator() )->inline_styles( '<html><head>' . $style . '</head><body><h2>Heading</h2></body></html>' );
		$this->assertMatchesRegularExpression( '~<style\b[^>]*media="screen"[^>]*>' . preg_quote( $media, '~' ) . '</style>~i', $html );
		$this->assertSame( 1, substr_count( $html, '#008844' ) );
	}
}
