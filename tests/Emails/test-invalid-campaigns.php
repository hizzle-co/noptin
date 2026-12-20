<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

/** Invalid campaign loads must be diagnosable without creating phantom list rows. */
class Test_Invalid_Campaigns extends Noptin_Regression_Test_Case {

	/** Existing ordinary posts report their ID and actual type before being rejected. */
	public function test_wrong_post_type_reports_incorrect_usage() {
		$id = self::factory()->post->create();
		$this->setExpectedIncorrectUsage( 'Hizzle\Noptin\Emails\Email::init' );
		$messages = array();
		add_action( 'doing_it_wrong_run', static function ( $function, $message ) use ( &$messages ) {
			if ( 'Hizzle\Noptin\Emails\Email::init' === $function ) {
				$messages[] = $message;
			}
		}, 10, 2 );
		$email = new Hizzle\Noptin\Emails\Email( get_post( $id ) );
		$this->assertFalse( $email->exists() );
		$this->assertSame( 0, $email->id );
		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( (string) $id, $messages[0] );
		$this->assertStringContainsString( '"post"', $messages[0] );
		$this->assertNull( ( new Hizzle\Noptin\Emails\REST( 'noptin-campaign' ) )->get_list_data( $email ) );
	}

	/** New drafts and stale IDs remain quiet and cannot produce saved list data. */
	public function test_empty_and_missing_campaigns_have_no_list_data() {
		$id = self::factory()->post->create();
		wp_delete_post( $id, true );
		$controller = new Hizzle\Noptin\Emails\REST( 'noptin-campaign' );
		foreach ( array( 0, $id ) as $value ) {
			$email = new Hizzle\Noptin\Emails\Email( $value );
			$this->assertFalse( $email->exists() );
			$this->assertNull( $controller->get_list_data( $email ) );
		}
	}

	/** A saved untitled draft remains visible through the real REST listing. */
	public function test_valid_untitled_campaign_remains_in_list() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array(
			'post_type' => 'noptin-campaign',
			'post_status' => 'draft',
			'post_title' => '',
			'post_author' => get_current_user_id(),
			'meta_input' => array( 'campaign_type' => 'newsletter' ),
		) );
		$request = new WP_REST_Request( 'GET', '/wp/v2/noptin-campaign' );
		$request->set_query_params( array(
			'context' => 'edit', 'status' => 'draft', 'include' => array( $id ),
			'campaign_type' => 'newsletter', '_fields' => 'id,noptin_list',
		) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$rows = $response->get_data();
		$this->assertSame( array( $id ), array_column( $rows, 'id' ) );
		$this->assertIsArray( $rows[0]['noptin_list'] );
		$this->assertSame( 'draft', $rows[0]['noptin_list']['state'] );
	}
}