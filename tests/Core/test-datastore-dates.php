<?php
/** Direct date-wrapper regressions, including PHP 7.4's repeated-hour mutation. */
class Test_Datastore_Dates extends WP_UnitTestCase {
	/**
	 * Instants on both sides of the repeated hour and ordinary offset conversions.
	 *
	 * @return array Named timestamp and timezone cases.
	 */
	public static function date_cases() {
		return array(
			'new-york-before-fallback' => array( 1793509200, 'America/New_York' ),
			'new-york-after-fallback'  => array( 1793512800, 'America/New_York' ),
			'boise-after-fallback'     => array( 1604219400, 'America/Boise' ),
			'utc'                     => array( 1793512800, 'UTC' ),
			'positive-offset'         => array( 1793512800, 'Asia/Kathmandu' ),
			'before-unix-epoch'        => array( -1, 'UTC' ),
		);
	}

	/**
	 * Reading timestamps must preserve the instant, local offset, and timezone.
	 *
	 * @dataProvider date_cases
	 * @param int    $timestamp Original Unix instant.
	 * @param string $timezone Named timezone.
	 */
	public function test_timestamp_reads_do_not_mutate_dates( $timestamp, $timezone ) {
		$date = new \Hizzle\Store\Date_Time( '@' . $timestamp );
		$date->setTimezone( new DateTimeZone( $timezone ) );
		$formatted = $date->format( DATE_ATOM );
		$offset = $date->getOffset();
		for ( $read = 0; $read < 3; ++$read ) {
			$this->assertSame( $timestamp, $date->getTimestamp() );
			$this->assertSame( $formatted, $date->format( DATE_ATOM ) );
			$this->assertSame( $timezone, $date->getTimezone()->getName() );
			$this->assertSame( gmdate( 'Y-m-d H:i:s', $timestamp ), $date->utc() );
			$this->assertSame( $timestamp + $offset, $date->getOffsetTimestamp() );
		}
		// Subsequent edits must read their new instant, rather than a cached timestamp.
		$date->setTimestamp( $timestamp + 7200 );
		$this->assertSame( $timestamp + 7200, $date->getTimestamp() );
	}
}
