<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Subscribers\Privacy;
use Hizzle\Noptin\Emails\Logs\Main as Logs;

/** Personal-data callbacks must isolate addresses and accurately report retained data. */
class Test_Subscriber_Privacy extends Noptin_Regression_Test_Case {
	/**
	 * Create one disposable subscriber.
	 *
	 * @param array $props Subscriber overrides.
	 * @return object Saved subscriber.
	 */
	private function subscriber( $props = array() ) {
		$id = add_noptin_subscriber( array_merge( array(
			'email' => wp_generate_uuid4() . '@example.test', 'status' => 'subscribed',
		), $props ) );
		$this->assertTrue( is_numeric( $id ) );
		return noptin_get_subscriber( $id );
	}

	/** Register callbacks without removing other plugins' privacy handlers. */
	public function test_registration_preserves_other_exporters_and_erasers() {
		$existing = array( 'other' => array( 'callback' => '__return_true' ) );
		$exporters = Privacy::register_exporter( $existing );
		$erasers = Privacy::register_eraser( $existing );
		$this->assertSame( $existing['other'], $exporters['other'] );
		$this->assertSame( $existing['other'], $erasers['other'] );
		$this->assertTrue( is_callable( $exporters['noptin']['callback'] ) );
		$this->assertTrue( is_callable( $erasers['noptin']['callback'] ) );
	}

	/** Exports include meaningful zero/false values, option labels, dates, and Unicode. */
	public function test_export_preserves_zero_values_and_only_selected_subscriber() {
		$person = $this->subscriber( array( 'first_name' => 'Zoë 東京', 'confirmed' => false, 'tags' => array( 'one', 'other' ) ) );
		$neighbor = $this->subscriber( array( 'first_name' => 'Private neighbor' ) );
		add_filter( 'noptin_known_subscriber_smart_tags', static function () {
			return array(
				'email' => array( 'label' => 'Email' ),
				'first_name' => array( 'label' => 'Name' ),
				'confirmed' => array( 'label' => 'Confirmed' ),
				'total_emails_sent' => array( 'label' => 'Delivered' ),
				'tags' => array( 'label' => 'Interests', 'options' => array( 'one' => 'First choice' ) ),
				'date_created' => array( 'label' => 'Created' ),
			);
		} );
		$result = Privacy::export_subscriber_data( $person->get_email() );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['data'] );
		$this->assertSame( 'subscriber-' . $person->get_id(), $result['data'][0]['item_id'] );
		$values = array_column( $result['data'][0]['data'], 'value', 'name' );
		$this->assertSame( 'Zoë 東京', $values['Name'] );
		$this->assertSame( 'No', $values['Confirmed'] );
		$this->assertSame( '0', $values['Delivered'] );
		$this->assertSame( 'First choice, other', $values['Interests'] );
		$this->assertNotEmpty( $values['Created'] );
		$this->assertStringNotContainsString( $neighbor->get_email(), wp_json_encode( $result ) );
		$this->assertTrue( noptin_get_subscriber( $person->get_id() )->exists() );
	}

	/** Invalid addresses must never resolve through numeric subscriber IDs. */
	public function test_callbacks_reject_id_aliases_and_invalid_addresses() {
		$person = $this->subscriber();
		foreach ( array( (string) $person->get_id(), '', 'invalid-address', null, array( $person->get_email() ) ) as $invalid ) {
			$this->assertSame( array(), Privacy::export_subscriber_data( $invalid )['data'] );
			$this->assertFalse( Privacy::erase_subscriber_data( $invalid )['items_removed'] );
			$this->assertTrue( noptin_get_subscriber( $person->get_id() )->exists() );
		}
	}

	/** Missing addresses complete quietly and never create a subscriber. */
	public function test_missing_address_is_a_noop() {
		$email = wp_generate_uuid4() . '@example.test';
		$this->assertSame( array( 'data' => array(), 'done' => true ), Privacy::export_subscriber_data( $email ) );
		$result = Privacy::erase_subscriber_data( $email );
		$this->assertTrue( $result['done'] );
		$this->assertFalse( $result['items_removed'] );
		$this->assertFalse( noptin_get_subscriber( $email )->exists() );
	}

	/** Erasure removes all target log pages and metadata, while retaining neighboring addresses. */
	public function test_erasure_removes_all_log_pages_without_touching_neighbors() {
		$person = $this->subscriber();
		$neighbor = $this->subscriber();
		update_noptin_subscriber_meta( $person->get_id(), 'privacy_fixture', 'personal value' );
		for ( $i = 0; $i < 105; ++$i ) {
			$this->assertTrue( is_numeric( Logs::create( 'send', $i + 1, $person->get_email(), '1' ) ) );
		}
		$neighbor_log = Logs::create( 'send', 500, $neighbor->get_email(), '1' );
		$removed = false;
		for ( $page = 1; $page <= 10; ++$page ) {
			$result = Privacy::erase_subscriber_data( $person->get_email(), $page );
			$removed = $removed || $result['items_removed'];
			$this->assertFalse( $result['items_retained'], wp_json_encode( $result ) );
			if ( $result['done'] ) { break; }
		}
		$this->assertTrue( $removed );
		$this->assertTrue( $result['done'] );
		$this->assertFalse( noptin_get_subscriber( $person->get_id() )->exists() );
		$this->assertSame( 0, (int) Logs::query( array( 'email' => $person->get_email() ), 'count' ) );
		$this->assertSame( '', get_noptin_subscriber_meta( $person->get_id(), 'privacy_fixture', true ) );
		$this->assertTrue( noptin_get_subscriber( $neighbor->get_id() )->exists() );
		$this->assertTrue( Logs::get( $neighbor_log )->exists() );
		$this->assertFalse( Privacy::erase_subscriber_data( $person->get_email() )['items_removed'] );
	}

	/** A recipient may have logs without having a subscriber row. */
	public function test_log_only_erasure_reports_removed_items() {
		$email = wp_generate_uuid4() . '@example.test';
		$id = Logs::create( 'send', 100, $email, '1' );
		$result = Privacy::erase_subscriber_data( $email );
		$this->assertTrue( $result['items_removed'], wp_json_encode( $result ) );
		$this->assertSame( 0, (int) Logs::query( array( 'id' => $id ), 'count' ) );
		$this->assertTrue( $result['done'] );
	}

	/** A failed delete must be reported as retained rather than successful erasure. */
	public function test_delete_failure_retains_the_subscriber_and_reports_it() {
		$person = $this->subscriber();
		add_action( 'noptin_subscriber_before_delete', static function () {
			throw new \Hizzle\Store\Store_Exception( 'privacy_delete_failed', 'Isolated privacy deletion failure.' );
		} );
		$result = Privacy::erase_subscriber_data( $person->get_email() );
		$this->assertTrue( $result['items_retained'] );
		$this->assertNotEmpty( $result['messages'] );
		$this->assertTrue( noptin_get_subscriber( $person->get_id() )->exists() );
	}
}
