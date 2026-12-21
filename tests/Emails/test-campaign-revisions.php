<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Emails\Email;

/** Campaign revisions remain independent snapshots of a real campaign parent. */
class Test_Campaign_Revisions extends Noptin_Regression_Test_Case {
	/**
	 * Create a draft with enough metadata to distinguish its type and subtype.
	 *
	 * @return Email Saved campaign.
	 */
	private function campaign() {
		$campaign = new Email( array(
			'type' => 'automation', 'status' => 'draft', 'author' => 1,
			'name' => 'Live campaign', 'subject' => 'Live subject',
			'content' => '<!-- wp:paragraph --><p>Live body</p><!-- /wp:paragraph -->',
			'options' => array(
				'email_sender' => 'manual_recipients', 'email_type' => 'normal',
				'template' => 'paste', 'custom_css' => '', 'automation_type' => 'parent-kind',
			),
		) );
		$this->assertTrue( $campaign->save() );
		return $campaign;
	}

	/**
	 * Create a revision with optional historical campaign data.
	 *
	 * @param Email      $campaign Parent campaign.
	 * @param array|null $data Optional revision metadata.
	 * @return int Revision ID.
	 */
	private function revision( $campaign, $data = null ) {
		$id = self::factory()->post->create( array(
			'post_type' => 'revision', 'post_status' => 'inherit',
			'post_parent' => $campaign->id, 'post_title' => 'Historical title',
			'post_content' => '<!-- wp:paragraph --><p>Historical body</p><!-- /wp:paragraph -->',
		) );
		if ( null !== $data ) {
			update_metadata( 'post', $id, 'campaign_data', map_deep( (object) $data, 'addslashes_strings_only' ) );
		}
		return $id;
	}

	/** Loading historical metadata must not upgrade or overwrite either snapshot. */
	public function test_loading_revision_uses_its_own_data_without_writes() {
		$campaign = $this->campaign();
		$data = $campaign->options;
		$data['subject'] = 'Historical subject';
		$data['automation_type'] = 'historical-kind';
		unset( $data['email_sender'], $data['custom_css'] );
		$id = $this->revision( $campaign, $data );
		$parent_before = get_post_meta( $campaign->id );
		$revision_before = get_post_meta( $id );
		$email = Email::from( $id );
		$this->assertTrue( $email->exists() );
		$this->assertSame( $id, $email->id );
		$this->assertSame( $campaign->id, (int) $email->parent_id );
		$this->assertSame( 'automation', $email->type );
		$this->assertSame( 'historical-kind', $email->get_sub_type() );
		$this->assertSame( 'Historical subject', $email->subject );
		$this->assertSame( $parent_before, get_post_meta( $campaign->id ) );
		$this->assertSame( $revision_before, get_post_meta( $id ) );
	}

	/** Older revisions without campaign data can read their parent's settings quietly. */
	public function test_revision_without_metadata_falls_back_to_parent() {
		$campaign = $this->campaign();
		$id = $this->revision( $campaign );
		$parent_before = get_post_meta( $campaign->id );
		$email = Email::from( $id );
		$this->assertSame( 'Live subject', $email->subject );
		$this->assertSame( 'automation', $email->type );
		$this->assertSame( 'parent-kind', $email->get_sub_type() );
		$this->assertFalse( metadata_exists( 'post', $id, 'campaign_data' ) );
		$this->assertSame( $parent_before, get_post_meta( $campaign->id ) );
	}

	/** Saving a revision keeps its identity and writes metadata only to that revision. */
	public function test_saving_revision_preserves_parent_and_literal_metadata() {
		$campaign = $this->campaign();
		$data = $campaign->options;
		$data['subject'] = 'Historical subject';
		$data['automation_type'] = 'historical-kind';
		$id = $this->revision( $campaign, $data );
		$parent_before = get_post( $campaign->id, ARRAY_A );
		$parent_meta = get_post_meta( $campaign->id );
		$email = Email::from( $id );
		$email->subject = 'Edited historical subject';
		$email->options['literal'] = (object) array( 'path' => 'C:\emails\archive', 'text' => '[[literal]] "quoted" \value' );
		$this->assertTrue( $email->save() );
		$this->assertSame( 'revision', get_post_type( $id ) );
		$this->assertSame( 'inherit', get_post_status( $id ) );
		$this->assertSame( $campaign->id, wp_get_post_parent_id( $id ) );
		$this->assertSame( $parent_before, get_post( $campaign->id, ARRAY_A ) );
		$this->assertSame( $parent_meta, get_post_meta( $campaign->id ) );
		$saved = Email::from( $id );
		$this->assertSame( 'Edited historical subject', $saved->subject );
		$this->assertSame( 'historical-kind', $saved->get_sub_type() );
		$this->assertSame( 'C:\emails\archive', $saved->options['literal']->path );
		$this->assertSame( '[[literal]] "quoted" \value', $saved->options['literal']->text );
	}

	/** An ordinary post revision or an orphan revision cannot become an email. */
	public function test_non_campaign_revisions_remain_invalid() {
		$post = self::factory()->post->create();
		foreach ( array( $post, 0 ) as $parent ) {
			$id = self::factory()->post->create( array(
				'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $parent,
			) );
			$this->setExpectedIncorrectUsage( 'Hizzle\Noptin\Emails\Email::init' );
			$this->assertFalse( Email::from( $id )->exists() );
			$this->assertSame( 'revision', get_post_type( $id ) );
		}
	}
}
