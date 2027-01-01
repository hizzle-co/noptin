<?php
/** Outlook image sizing in visual emails. */

use Hizzle\Noptin\Emails\Email;
use Hizzle\Noptin\Emails\Generate\Generator as Email_Generator;

require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Verify the HTML width attributes delivered to mail clients. */
class Test_Email_Image_Widths extends Noptin_Regression_Test_Case {

	/** Read the generated widths in document order. */
	private function widths( $html ) {
		$widths = array();
		foreach ( Email_Generator::load_html_document( $html )->getElementsByTagName( 'img' ) as $image ) {
			$widths[] = $image->getAttribute( 'width' );
		}
		return $widths;
	}

	/** Exercise the final HTML cleanup with a complete body. */
	private function clean( $content ) {
		return $this->widths( ( new Email_Generator() )->clean_html( '<html><body>' . $content . '</body></html>' ) );
	}

	/** Width may be the final declaration, with or without a trailing semicolon. */
	public function test_column_width_order() {
		$html = '';
		foreach ( array( 'width:50%;overflow:hidden', 'overflow:hidden;width:50%;', 'width:50%', 'max-width:90%; WIDTH:50% !important' ) as $style ) {
			$html .= '<div class="noptin-column" style="' . $style . '"><img src="one.jpg"></div>';
		}
		$this->assertSame( array( '300', '300', '300', '300' ), $this->clean( $html ) );
	}

	/** A half-width column starts with the space left after the section padding. */
	public function test_padded_half_width_columns() {
		$html = '';
		foreach ( array( 600, 480 ) as $width ) {
			$html .= '<div style="width:100%;max-width:' . $width . 'px;padding:0 20px">
				<div class="noptin-column" style="width:50%"><div style="padding:10px">
					<img src="photo.jpg">
				</div></div>
			</div>';
		}
		$this->assertSame( array( '260', '200' ), $this->clean( $html ) );
	}

	/** Nested percentages use the parent content box and round only once. */
	public function test_nested_columns_and_siblings() {
		$html = '<div style="width:100%;max-width:501px;margin:auto">
			<div class="noptin-column" style="width:50%">
				<div class="noptin-column" style="width:50%"><img src="inner.jpg"></div>
				<img src="outer.jpg">
			</div>
			<div class="noptin-column" style="width:50%"><img src="sibling.jpg"></div>
		</div>';
		$this->assertSame( array( '125', '251', '251' ), $this->clean( $html ) );
	}

	/** Exercise actual section markup, CSS inlining, default column gutters and image margins. */
	public function test_visual_email_spacing() {
		$content = noptin_email_wrap_group_block(
			'<div class="noptin-columns"><div class="noptin-column" style="width:50%"><div>
				<table width="100%"><tr><td class="noptin-column__inner" style="padding:0 10px">
					<div style="margin:4px 8px 6px 12px"><img src="https://example.org/example.jpg"></div>
				</td></tr></table>
			</div></div></div>'
		);
		$generator = new Email_Generator(
			array(
				'type'     => 'visual',
				'campaign' => new Email( 0 ),
				'content'  => str_replace( '600px', '480px', $content ),
				'track'    => false,
			)
		);
		// (480 - 40 section padding) / 2 - 20 gutters - 20 cell padding - 20 margins.
		$this->assertSame( array( '160' ), $this->widths( $generator->generate() ) );
	}

	/** Custom sections, table attributes and later longhands constrain each level. */
	public function test_custom_sections_and_spacing() {
		$html = '<div style="width:100%;max-width:720px;margin-left:auto;margin-right:auto">
			<table width="100%" style="width:100%;max-width:680px"><tr><td style="padding:5px 20px 0;padding-left:10px">
				<div style="margin:0 5%"><img src="wide.jpg"></div>
			</td></tr></table>
		</div>
		<table width="480"><tr><td style="padding-left:20px;padding-right:20px">
			<div class="noptin-column" style="width:50%;padding:10px"><img src="small.jpg"></div>
		</td></tr></table>';
		$this->assertSame( array( '585', '200' ), $this->clean( $html ) );
	}

	/** Inherit through wrappers, resolve font percentages against the parent and isolate siblings. */
	public function test_inherited_em_widths() {
		$html = '<div style="font-size:15pt">
			<div style="font-size:125%"><div><img src="inherit.jpg" style="width:10em"></div>
				<div style="font-size:.8em;max-width:12em;padding:0 .5em"><img src="child.jpg"></div>
			</div>
			<img src="sibling.jpg" style="width:10em">
		</div>';
		$this->assertSame( array( '250', '220', '200' ), $this->clean( $html ) );
	}

	/** A root rem uses the initial font size. Descendants use the resolved root, even with a different body font. */
	public function test_root_font_and_rem_spacing() {
		$html = '<html style="font-size:1.25rem"><body style="font-size:12px">
			<div style="width:25rem;padding:0 1rem;margin-left:1em;margin-right:6pt"><img src="root.jpg"></div>
			<div style="font-size:1.5rem"><img src="local.jpg" style="width:10em"></div>
		</body></html>';
		$this->assertSame( array( '440', '300' ), $this->widths( ( new Email_Generator() )->clean_html( $html ) ) );
		$this->assertSame( array( '320' ), $this->clean( '<div style="font-size:24px"><img style="width:20rem" src="default.jpg"></div>' ) );
	}

	/** Preserve fractional points until the final width and ignore unsupported viewport units. */
	public function test_points_and_mixed_spacing() {
		$html = '<div style="width:360pt;font-size:18px;padding:0 1em">
			<div style="width:50%;margin:0 6pt 0 .5rem;padding-left:1.5em"><img src="mixed.jpg"></div>
			<img src="fraction.jpg" style="max-width:100pt;margin:0 1pt">
			<div style="width:30vw;font-size:bad"><img style="width:5em" src="fallback.jpg"></div>
		</div>';
		$this->assertSame( array( '179', '131', '90' ), $this->clean( $html ) );
	}

	/** The visual pipeline must preserve the font context while inlining email styles. */
	public function test_visual_email_font_units() {
		$generator = new Email_Generator(
			array(
				'type'     => 'visual',
				'campaign' => new Email( 0 ),
				'content'  => '<div style="font-size:15pt;max-width:24em;padding:0 1em">
					<div style="margin:0 9pt"><img src="https://example.org/photo.jpg"></div></div>',
				'track'    => false,
			)
		);
		$this->assertSame( array( '416' ), $this->widths( $generator->generate() ) );
	}

	/** Never override authored attributes or emit negative or nonnumeric fallbacks. */
	public function test_explicit_and_invalid_dimensions() {
		$html = '<img src="default.jpg"><img width="48" src="icon.jpg"><img width="75%" src="explicit.jpg">
			<div style="width:400px"><img style="width:50%;max-width:170px" src="limited.jpg">
			<img style="width:120px" src="fixed.jpg"><img style="width:auto;max-width:100%" src="auto.jpg"></div>
			<div style="width:bogus;padding:invalid;margin:auto"><img src="bad.jpg"></div>
			<div style="width:20px;padding:20px"><img src="tiny.jpg"></div>';
		$this->assertSame( array( '600', '48', '75%', '170', '120', '400', '600', '1' ), $this->clean( $html ) );
	}
}
